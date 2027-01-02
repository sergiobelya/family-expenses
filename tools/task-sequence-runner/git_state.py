from __future__ import annotations

import hashlib
import hmac
import json
import os
import stat
import subprocess
import tempfile
from dataclasses import dataclass
from pathlib import Path, PurePosixPath
from typing import Any
from urllib.parse import parse_qsl, urlsplit

from manifest import TaskManifest


CHECKPOINT_VERSION = 5
CHECKPOINT_PHASES = {
    "ready",
    "branch",
    "implement",
    "verify",
    "review",
    "commit",
    "push_pending",
    "pushed",
    "sequence_complete",
    "sequence_cancelled",
}
HEAD_ADOPTION_PHASES = {"ready", "branch", "implement", "verify", "review"}


class RunnerError(RuntimeError):
    pass


@dataclass(frozen=True)
class GitSnapshot:
    root: Path
    branch: str
    head: str
    remotes: tuple[str, ...]
    push_remote: str | None
    remote_fingerprints: dict[str, str]
    untracked_files: tuple[str, ...]
    untracked_hashes: dict[str, str]
    changed_paths: tuple[str, ...]
    tracked_dirty: bool
    state_sha256: str


def discover_repository(cwd: Path) -> Path:
    result = _git(cwd, ["rev-parse", "--show-toplevel"], check=False)
    if result.returncode != 0:
        raise RunnerError("The current directory is not inside a Git repository.")
    return Path(result.stdout.decode().strip()).resolve()


def inspect_git(root: Path) -> GitSnapshot:
    branch_result = _git(root, ["symbolic-ref", "--quiet", "--short", "HEAD"], check=False)
    if branch_result.returncode != 0:
        raise RunnerError("The repository is in detached-HEAD state.")
    branch = branch_result.stdout.decode().strip()

    head_result = _git(root, ["rev-parse", "--verify", "HEAD"], check=False)
    if head_result.returncode != 0:
        raise RunnerError("The repository has no commit at HEAD.")
    head = head_result.stdout.decode().strip()

    remotes_result = _git(root, ["remote"], check=False)
    if remotes_result.returncode != 0:
        raise RunnerError("Unable to inspect Git remotes.")
    remotes = tuple(line for line in remotes_result.stdout.decode().splitlines() if line)
    remote_fingerprints: dict[str, str] = {}
    for remote in remotes:
        fetch_urls = _remote_urls(root, remote, push=False)
        push_urls = _remote_urls(root, remote, push=True)
        if not fetch_urls or not push_urls:
            raise RunnerError("A configured Git remote has no fetch URL.")
        normalized_urls = [
            "fetch\0" + "\0".join(sorted(_credential_free_remote_url(url) for url in fetch_urls)),
            "push\0" + "\0".join(sorted(_credential_free_remote_url(url) for url in push_urls)),
        ]
        remote_fingerprints[remote] = hashlib.sha256("\0".join(normalized_urls).encode("utf-8")).hexdigest()
    push_remote = "origin" if "origin" in remotes else remotes[0] if len(remotes) == 1 else None

    untracked_result = _git(root, ["ls-files", "--others", "--exclude-standard", "-z"], check=False)
    if untracked_result.returncode != 0:
        raise RunnerError("Unable to inspect untracked Git paths.")
    untracked_files = tuple(
        sorted(
            os.fsdecode(path)
            for path in untracked_result.stdout.split(b"\0")
            if path and not _is_generated_python_bytecode_path(os.fsdecode(path))
        )
    )
    untracked_hashes = {path: _hash_untracked_path(root / path) for path in untracked_files}

    tracked_result = _git(root, ["diff", "--quiet", "HEAD", "--"], check=False)
    if tracked_result.returncode not in (0, 1):
        raise RunnerError("Unable to inspect tracked Git changes.")
    tracked_dirty = tracked_result.returncode == 1
    changed_result = _git(root, ["diff", "--name-only", "-z", "--no-renames", "HEAD", "--"], check=False)
    if changed_result.returncode != 0:
        raise RunnerError("Unable to list changed tracked Git paths.")
    tracked_paths = (os.fsdecode(path) for path in changed_result.stdout.split(b"\0") if path)
    changed_paths = tuple(sorted(set(tracked_paths).union(untracked_files)))
    state_sha256 = _git_state_digest(root, untracked_hashes)

    return GitSnapshot(
        root,
        branch,
        head,
        remotes,
        push_remote,
        remote_fingerprints,
        untracked_files,
        untracked_hashes,
        changed_paths,
        tracked_dirty,
        state_sha256,
    )


def validate_preflight(snapshot: GitSnapshot, manifest: TaskManifest) -> None:
    if not snapshot.remotes:
        raise RunnerError("Preflight requires at least one configured Git remote.")
    if snapshot.push_remote is None:
        raise RunnerError("Preflight is ambiguous: configure an 'origin' remote or keep exactly one remote.")
    for variable in ("GIT_AUTHOR_IDENT", "GIT_COMMITTER_IDENT"):
        result = _git(snapshot.root, ["var", variable], check=False)
        if result.returncode != 0:
            raise RunnerError("Preflight requires configured Git author and committer identity.")

    if snapshot.tracked_dirty:
        raise RunnerError("Preflight blocked: tracked files have staged or unstaged changes.")
    completed_tasks = [task.task_id for task in manifest.tasks if task.completed]
    if completed_tasks:
        raise RunnerError("Preflight blocked: the manifest contains tasks already marked complete.")

    for task in manifest.tasks:
        ref = f"refs/heads/{task.branch_name}"
        format_result = _git(snapshot.root, ["check-ref-format", "--branch", task.branch_name], check=False)
        if format_result.returncode != 0:
            raise RunnerError(f"Preflight blocked: generated branch name is invalid for task {task.task_id}.")
        result = _git(snapshot.root, ["show-ref", "--verify", "--quiet", ref], check=False)
        if result.returncode == 0:
            raise RunnerError(f"Preflight blocked: task branch already exists: {task.branch_name}.")
        if result.returncode != 1:
            raise RunnerError("Unable to check whether a planned local branch already exists.")


def checkpoint_path(root: Path, manifest_sha256: str) -> Path:
    if len(manifest_sha256) != 64 or any(character not in "0123456789abcdef" for character in manifest_sha256):
        raise RunnerError("Manifest checkpoint key must be a SHA-256 digest.")
    metadata_path = f"task-sequence-runner/sequences/{manifest_sha256}/state.json"
    result = _git(root, ["rev-parse", "--git-path", metadata_path], check=False)
    if result.returncode != 0:
        raise RunnerError("Unable to resolve the Git metadata checkpoint path.")
    path = Path(os.fsdecode(result.stdout).strip())
    return path if path.is_absolute() else (root / path).resolve()


def create_initial_checkpoint(root: Path, manifest: TaskManifest) -> tuple[Path, dict[str, Any]]:
    snapshot = inspect_git(root)
    validate_preflight(snapshot, manifest)
    state_file = checkpoint_path(root, manifest.sha256)
    if state_file.exists():
        raise RunnerError("A task-sequence checkpoint already exists; use --resume or inspect it manually.")
    _assert_no_other_active_sequences(state_file.parent.parent, manifest.sha256)

    state: dict[str, Any] = {
        "version": CHECKPOINT_VERSION,
        "repository_root": str(snapshot.root),
        "manifest_sha256": manifest.sha256,
        "task_index": 0,
        "phase": "ready",
        "branch": snapshot.branch,
        "push_remote": snapshot.push_remote,
        "remote_fingerprints": snapshot.remote_fingerprints,
        "expected_head": snapshot.head,
        "git_state_sha256": snapshot.state_sha256,
        "untracked_baseline": list(snapshot.untracked_files),
        "untracked_baseline_sha256": snapshot.untracked_hashes,
        "task_id": None,
        "target_branch": None,
        "target_task_index": None,
        "check_status": "not_started",
        "review_cycle": 0,
        "pending_findings": [],
        "commit_type": None,
        "scoped_paths": [],
        "commit_message": None,
        "last_step": "preflight",
        "last_result": "passed",
    }
    write_checkpoint(state_file, state, exclusive=True)
    return state_file, state


def validate_resume(root: Path, manifest: TaskManifest) -> tuple[Path, dict[str, Any]]:
    state_file, state = read_checkpoint(root, manifest)
    if state["phase"] == "sequence_cancelled":
        raise RunnerError("This task sequence was cancelled and cannot be resumed.")
    snapshot = inspect_git(root)
    if not snapshot.remotes:
        raise RunnerError("Resume blocked: no Git remote is configured.")
    if snapshot.push_remote != state["push_remote"] or snapshot.remote_fingerprints != state["remote_fingerprints"]:
        raise RunnerError("Resume blocked: configured Git remote target changed since the checkpoint.")
    if state["phase"] == "branch":
        if snapshot.branch not in {state["branch"], state["target_branch"]}:
            raise RunnerError("Resume blocked: active branch does not match the saved branch intent.")
        if snapshot.head != state["expected_head"] or snapshot.state_sha256 != state["git_state_sha256"]:
            raise RunnerError("Resume blocked: Git state differs from the saved branch intent.")
        return state_file, state

    if snapshot.branch != state["branch"]:
        raise RunnerError("Resume blocked: current branch differs from the checkpoint.")
    if state["phase"] == "commit" and snapshot.head != state["expected_head"]:
        if commit_matches_checkpoint(root, state, snapshot):
            return state_file, state
        raise RunnerError("Resume blocked: HEAD does not match the saved commit intent.")
    if snapshot.head != state["expected_head"]:
        raise RunnerError("Resume blocked: current HEAD differs from the checkpoint.")
    if snapshot.state_sha256 != state["git_state_sha256"]:
        raise RunnerError("Resume blocked: Git working-tree state differs from the checkpoint.")
    return state_file, state


def read_checkpoint(root: Path, manifest: TaskManifest) -> tuple[Path, dict[str, Any]]:
    state_file = checkpoint_path(root, manifest.sha256)
    try:
        state = json.loads(state_file.read_text(encoding="utf-8"))
    except FileNotFoundError as error:
        raise RunnerError("No task-sequence checkpoint exists to resume.") from error
    except (OSError, UnicodeDecodeError, json.JSONDecodeError) as error:
        raise RunnerError("The task-sequence checkpoint is unreadable or malformed.") from error

    expected_keys = {
        "version",
        "repository_root",
        "manifest_sha256",
        "task_index",
        "phase",
        "branch",
        "push_remote",
        "remote_fingerprints",
        "expected_head",
        "git_state_sha256",
        "untracked_baseline",
        "untracked_baseline_sha256",
        "task_id",
        "target_branch",
        "target_task_index",
        "check_status",
        "review_cycle",
        "pending_findings",
        "commit_type",
        "scoped_paths",
        "commit_message",
        "last_step",
        "last_result",
    }
    if not isinstance(state, dict) or set(state) != expected_keys:
        raise RunnerError("The checkpoint does not match the supported schema.")
    if type(state["version"]) is not int or state["version"] != CHECKPOINT_VERSION:
        raise RunnerError("Unsupported checkpoint version.")
    if state["repository_root"] != str(root.resolve()):
        raise RunnerError("Checkpoint belongs to a different repository path.")
    if state["push_remote"] is not None and not isinstance(state["push_remote"], str):
        raise RunnerError("Checkpoint push remote is invalid.")
    if not isinstance(state["remote_fingerprints"], dict) or any(
        not isinstance(remote, str) or not isinstance(fingerprint, str)
        for remote, fingerprint in state["remote_fingerprints"].items()
    ):
        raise RunnerError("Checkpoint remote fingerprints are invalid.")
    if state["push_remote"] is not None and state["push_remote"] not in state["remote_fingerprints"]:
        raise RunnerError("Checkpoint push remote is not in the configured remote set.")
    if state["manifest_sha256"] != manifest.sha256:
        raise RunnerError("The manifest changed since this checkpoint was created.")
    if type(state["task_index"]) is not int or not 0 <= state["task_index"] <= len(manifest.tasks):
        raise RunnerError("Checkpoint task index is outside the manifest.")
    if not isinstance(state["phase"], str) or state["phase"] not in CHECKPOINT_PHASES:
        raise RunnerError("Checkpoint phase is invalid.")
    for key in ("manifest_sha256", "branch", "expected_head", "git_state_sha256", "last_step", "last_result"):
        if not isinstance(state[key], str):
            raise RunnerError(f"Checkpoint field {key} is invalid.")
    if not isinstance(state["untracked_baseline"], list) or any(
        not isinstance(path, str) for path in state["untracked_baseline"]
    ):
        raise RunnerError("Checkpoint untracked baseline is invalid.")
    baseline_hashes = state["untracked_baseline_sha256"]
    if not isinstance(baseline_hashes, dict) or set(baseline_hashes) != set(state["untracked_baseline"]):
        raise RunnerError("Checkpoint baseline fingerprints are invalid.")
    if any(not isinstance(value, str) for value in baseline_hashes.values()):
        raise RunnerError("Checkpoint baseline fingerprints are invalid.")
    completed_sequence = state["phase"] == "sequence_complete"
    if completed_sequence != (state["task_index"] == len(manifest.tasks)):
        raise RunnerError("Checkpoint completion phase and task index disagree.")
    expected_task_id = None if completed_sequence else manifest.tasks[state["task_index"]].task_id
    if state["task_id"] != expected_task_id and not (
        state["phase"] in {"ready", "branch"} and state["task_id"] is None
    ) and not (state["phase"] == "sequence_cancelled" and state["task_id"] is None):
        raise RunnerError("Checkpoint task ID is invalid.")
    if state["target_branch"] is not None and not isinstance(state["target_branch"], str):
        raise RunnerError("Checkpoint target branch is invalid.")
    if state["target_task_index"] is not None and (
        type(state["target_task_index"]) is not int
        or not 0 <= state["target_task_index"] < len(manifest.tasks)
    ):
        raise RunnerError("Checkpoint target task index is invalid.")
    if state["phase"] == "branch":
        target_index = state["target_task_index"]
        if target_index is None or state["target_branch"] != manifest.tasks[target_index].branch_name:
            raise RunnerError("Checkpoint branch intent is invalid.")
        if target_index not in {state["task_index"], state["task_index"] + 1}:
            raise RunnerError("Checkpoint branch intent skips a task.")
        if target_index > state["task_index"] and not manifest.tasks[state["task_index"]].completed:
            raise RunnerError("Checkpoint cannot create the next branch before the previous task is complete.")
    elif state["target_branch"] is not None or state["target_task_index"] is not None:
        raise RunnerError("Checkpoint has branch intent fields outside the branch phase.")
    if not isinstance(state["scoped_paths"], list) or any(
        not isinstance(path, str)
        or not path
        or "\0" in path
        or PurePosixPath(path).is_absolute()
        or ".." in PurePosixPath(path).parts
        for path in state["scoped_paths"]
    ):
        raise RunnerError("Checkpoint scoped paths are invalid.")
    if state["commit_message"] is not None and not isinstance(state["commit_message"], str):
        raise RunnerError("Checkpoint commit message is invalid.")
    valid_commit_types = {"feat", "fix", "refactor", "docs", "test", "ci", "chore", "perf", "build", "security"}
    if state["commit_type"] is not None and (
        not isinstance(state["commit_type"], str) or state["commit_type"] not in valid_commit_types
    ):
        raise RunnerError("Checkpoint commit type is invalid.")
    if state["phase"] in {"commit", "push_pending", "pushed"} and (
        not state["scoped_paths"] or not state["commit_message"] or state["commit_type"] is None
    ):
        raise RunnerError("Checkpoint commit intent is incomplete.")
    if state["phase"] in {"commit", "push_pending", "pushed"} and not manifest.tasks[state["task_index"]].completed:
        raise RunnerError("Checkpoint cannot commit or push a task that is not marked complete in its backlog.")
    if not isinstance(state["check_status"], str) or state["check_status"] not in {
        "not_started",
        "passed",
        "failed",
    }:
        raise RunnerError("Checkpoint check status is invalid.")
    if type(state["review_cycle"]) is not int or state["review_cycle"] < 0:
        raise RunnerError("Checkpoint review cycle is invalid.")
    if not isinstance(state["pending_findings"], list) or any(
        not isinstance(finding, dict)
        or set(finding) != {"severity", "critical", "file", "line"}
        or not isinstance(finding["severity"], str)
        or finding["severity"] not in {"P1", "P2", "P3"}
        or type(finding["critical"]) is not bool
        or not isinstance(finding["file"], str)
        or (finding["line"] is not None and type(finding["line"]) is not int)
        for finding in state["pending_findings"]
    ):
        raise RunnerError("Checkpoint pending findings are invalid.")
    for index, task in enumerate(manifest.tasks):
        if index < state["task_index"] and not task.completed:
            raise RunnerError(f"Checkpoint passed task {task.task_id}, but its backlog entry is not complete.")
        if index > state["task_index"] and task.completed:
            raise RunnerError(f"Task {task.task_id} is marked complete before the checkpoint reached it.")
    if state["phase"] == "ready" and manifest.tasks[state["task_index"]].completed:
        raise RunnerError("Checkpoint is ready to start a task already marked complete.")
    return state_file, state


def preview_sequence_cancellation(
    root: Path,
    manifest: TaskManifest,
) -> tuple[Path, dict[str, Any], GitSnapshot, str]:
    state_file, state = read_checkpoint(root, manifest)
    if state["phase"] in {"sequence_complete", "sequence_cancelled"}:
        raise RunnerError(f"Cannot cancel a task sequence in phase {state['phase']}.")

    snapshot = inspect_git(root)
    confirmation_token = _sequence_cancellation_token(manifest, state, snapshot)
    return state_file, state, snapshot, confirmation_token


def cancel_sequence(
    root: Path,
    manifest: TaskManifest,
    confirmation_token: str,
) -> tuple[Path, dict[str, Any], str]:
    state_file, state, snapshot, expected_token = preview_sequence_cancellation(root, manifest)
    if not hmac.compare_digest(confirmation_token, expected_token):
        raise RunnerError("Cancellation confirmation token is stale; preview cancellation again.")

    cancelled_from_phase = state["phase"]
    state.update(
        {
            "phase": "sequence_cancelled",
            "target_branch": None,
            "target_task_index": None,
            "last_step": "sequence_cancelled",
            "last_result": "cancelled_by_operator",
        }
    )
    write_checkpoint(state_file, state)
    return state_file, state, cancelled_from_phase


def _sequence_cancellation_token(
    manifest: TaskManifest,
    state: dict[str, Any],
    snapshot: GitSnapshot,
) -> str:
    token_payload = {
        "manifest_sha256": manifest.sha256,
        "checkpoint": state,
        "current_branch": snapshot.branch,
        "current_head": snapshot.head,
        "git_state_sha256": snapshot.state_sha256,
        "push_remote": snapshot.push_remote,
        "remote_fingerprints": snapshot.remote_fingerprints,
    }
    encoded = json.dumps(token_payload, sort_keys=True, separators=(",", ":")).encode("utf-8")
    return hashlib.sha256(encoded).hexdigest()


def commit_matches_checkpoint(root: Path, state: dict[str, Any], snapshot: GitSnapshot) -> bool:
    if snapshot.tracked_dirty:
        return False
    if set(snapshot.untracked_files) != set(state["untracked_baseline"]):
        return False
    if snapshot.untracked_hashes != state["untracked_baseline_sha256"]:
        return False

    parent_result = _git(root, ["rev-parse", "--verify", "HEAD^"], check=False)
    if parent_result.returncode != 0 or parent_result.stdout.decode().strip() != state["expected_head"]:
        return False
    subject_result = _git(root, ["show", "-s", "--format=%s", "HEAD"], check=False)
    if subject_result.returncode != 0 or subject_result.stdout.decode().rstrip("\n") != state["commit_message"]:
        return False
    paths_result = _git(
        root,
        ["diff-tree", "--no-commit-id", "--name-only", "--no-renames", "-z", "-r", "HEAD^", "HEAD"],
        check=False,
    )
    if paths_result.returncode != 0:
        return False
    committed_paths = {os.fsdecode(path) for path in paths_result.stdout.split(b"\0") if path}
    return committed_paths == set(state["scoped_paths"])


def _assert_no_other_active_sequences(sequences_directory: Path, current_manifest_sha256: str) -> None:
    if not sequences_directory.exists():
        return
    for checkpoint in sequences_directory.glob("*/state.json"):
        try:
            state = json.loads(checkpoint.read_text(encoding="utf-8"))
        except (OSError, UnicodeDecodeError, json.JSONDecodeError) as error:
            raise RunnerError("An existing task-sequence checkpoint is unreadable; refusing a new sequence.") from error
        if not isinstance(state, dict) or not isinstance(state.get("manifest_sha256"), str):
            raise RunnerError("An existing task-sequence checkpoint is malformed; refusing a new sequence.")
        if state["manifest_sha256"] != current_manifest_sha256 and state.get("phase") not in {
            "sequence_complete",
            "sequence_cancelled",
        }:
            raise RunnerError("Another manifest sequence is still active; resume or finish it before starting a new one.")


def preview_current_state_adoption(
    root: Path,
    manifest: TaskManifest,
) -> tuple[Path, dict[str, Any], tuple[str, ...], GitSnapshot, str]:
    state_file, state = read_checkpoint(root, manifest)
    snapshot = inspect_git(root)
    if not snapshot.remotes:
        raise RunnerError("Checkpoint adoption blocked: no Git remote is configured.")
    if snapshot.push_remote != state["push_remote"] or snapshot.remote_fingerprints != state["remote_fingerprints"]:
        raise RunnerError("Checkpoint adoption blocked: configured Git remote target changed.")
    if snapshot.branch != state["branch"] or snapshot.head != state["expected_head"]:
        raise RunnerError("Checkpoint adoption blocked: current branch or HEAD differs from the checkpoint.")

    _assert_original_untracked_baseline_unchanged(state, snapshot)

    original_baseline_paths = set(state["untracked_baseline"])
    adopted_paths = tuple(path for path in snapshot.changed_paths if path not in original_baseline_paths)
    confirmation_token = hashlib.sha256(
        (manifest.sha256 + "\0" + snapshot.state_sha256 + "\0" + "\0".join(adopted_paths)).encode("utf-8")
    ).hexdigest()
    return state_file, state, adopted_paths, snapshot, confirmation_token


def preview_current_head_adoption(
    root: Path,
    manifest: TaskManifest,
) -> tuple[
    Path,
    dict[str, Any],
    tuple[dict[str, str], ...],
    tuple[str, ...],
    GitSnapshot,
    str,
    tuple[dict[str, str | None], ...],
]:
    state_file, state = read_checkpoint(root, manifest)
    if state["phase"] not in HEAD_ADOPTION_PHASES:
        raise RunnerError("Checkpoint adoption blocked: HEAD cannot be adopted during commit, push, or completed phases.")

    snapshot = inspect_git(root)
    if not snapshot.remotes:
        raise RunnerError("Checkpoint adoption blocked: no Git remote is configured.")
    if snapshot.push_remote != state["push_remote"] or snapshot.remote_fingerprints != state["remote_fingerprints"]:
        raise RunnerError("Checkpoint adoption blocked: configured Git remote target changed.")

    allowed_branches = {state["branch"]}
    if state["phase"] == "branch" and state["target_branch"] is not None:
        allowed_branches.add(state["target_branch"])
    if snapshot.branch not in allowed_branches:
        raise RunnerError("Checkpoint adoption blocked: current branch differs from the checkpoint.")
    for path in state["untracked_baseline"]:
        if _is_generated_python_bytecode_path(path) or path in snapshot.untracked_hashes:
            continue
        if (root / path).exists() or (root / path).is_symlink():
            raise RunnerError(
                "Checkpoint adoption blocked: a baseline path still exists but is no longer untracked."
            )

    expected_head = state["expected_head"]
    if not _is_full_object_id(expected_head):
        raise RunnerError("Checkpoint adoption blocked: saved HEAD is not a full Git object ID.")
    if snapshot.head == expected_head:
        raise RunnerError("Checkpoint adoption blocked: there are no new commits to accept.")

    ancestry = _git(root, ["merge-base", "--is-ancestor", expected_head, snapshot.head], check=False)
    if ancestry.returncode == 1:
        raise RunnerError("Checkpoint adoption blocked: current HEAD is not a descendant of the checkpoint HEAD.")
    if ancestry.returncode != 0:
        raise RunnerError("Unable to verify that current HEAD descends from the checkpoint HEAD.")

    log_result = _git(
        root,
        ["log", "--reverse", "--topo-order", "--format=%H%x09%s", f"{expected_head}..{snapshot.head}"],
        check=False,
    )
    if log_result.returncode != 0:
        raise RunnerError("Unable to list commits proposed for HEAD adoption.")
    commits: list[dict[str, str]] = []
    for line in log_result.stdout.decode("utf-8", errors="replace").splitlines():
        object_id, separator, subject = line.partition("\t")
        if not separator or not _is_full_object_id(object_id):
            raise RunnerError("Git returned an invalid commit list for HEAD adoption.")
        commits.append({"sha": object_id, "subject": subject})
    if not commits:
        raise RunnerError("Checkpoint adoption blocked: no new commits were found between the two HEADs.")

    baseline_paths = {
        path for path in state["untracked_baseline"] if not _is_generated_python_bytecode_path(path)
    }
    working_tree_paths = tuple(path for path in snapshot.changed_paths if path not in baseline_paths)
    baseline_changes = _untracked_baseline_changes(state, snapshot)
    token_payload = {
        "checkpoint": state,
        "commits": commits,
        "baseline_changes": baseline_changes,
        "manifest_sha256": manifest.sha256,
        "snapshot": {
            "branch": snapshot.branch,
            "head": snapshot.head,
            "push_remote": snapshot.push_remote,
            "remote_fingerprints": snapshot.remote_fingerprints,
            "state_sha256": snapshot.state_sha256,
            "untracked_hashes": snapshot.untracked_hashes,
        },
    }
    token_bytes = json.dumps(token_payload, sort_keys=True, separators=(",", ":")).encode("utf-8")
    confirmation_token = hashlib.sha256(token_bytes).hexdigest()
    return state_file, state, tuple(commits), working_tree_paths, snapshot, confirmation_token, baseline_changes


def adopt_current_head(
    root: Path,
    manifest: TaskManifest,
    confirmation_token: str,
) -> tuple[
    Path,
    dict[str, Any],
    tuple[dict[str, str], ...],
    tuple[str, ...],
    bool,
    tuple[dict[str, str | None], ...],
]:
    (
        state_file,
        state,
        commits,
        working_tree_paths,
        snapshot,
        current_token,
        baseline_changes,
    ) = preview_current_head_adoption(root, manifest)
    if not hmac.compare_digest(confirmation_token, current_token):
        raise RunnerError("HEAD or working tree changed after the adoption preview; review a fresh preview first.")

    if inspect_git(root) != snapshot:
        raise RunnerError("Git state changed while confirming HEAD adoption; review a fresh preview first.")

    stable_baseline = [
        path
        for path in state["untracked_baseline"]
        if not _is_generated_python_bytecode_path(path) and path in snapshot.untracked_hashes
    ]
    state["untracked_baseline"] = stable_baseline
    state["untracked_baseline_sha256"] = {
        path: snapshot.untracked_hashes[path] for path in stable_baseline
    }
    state["expected_head"] = snapshot.head
    if not working_tree_paths:
        state["git_state_sha256"] = snapshot.state_sha256
    state["last_step"] = "operator_adopt_head"
    state["last_result"] = "checkpoint_head_accepted"
    working_tree_matches_checkpoint = state["git_state_sha256"] == snapshot.state_sha256
    write_checkpoint(state_file, state)
    return (
        state_file,
        state,
        commits,
        working_tree_paths,
        working_tree_matches_checkpoint,
        baseline_changes,
    )


def _untracked_baseline_changes(
    state: dict[str, Any],
    snapshot: GitSnapshot,
) -> tuple[dict[str, str | None], ...]:
    baseline_hashes = state["untracked_baseline_sha256"]
    changes: list[dict[str, str | None]] = []
    for path in sorted(baseline_hashes):
        if _is_generated_python_bytecode_path(path):
            continue
        previous_hash = baseline_hashes[path]
        current_hash = snapshot.untracked_hashes.get(path)
        if current_hash == previous_hash:
            continue
        changes.append(
            {
                "path": path,
                "status": "deleted" if current_hash is None else "modified",
                "previous_sha256": previous_hash,
                "current_sha256": current_hash,
            }
        )
    return tuple(changes)


def _assert_original_untracked_baseline_unchanged(state: dict[str, Any], snapshot: GitSnapshot) -> None:
    original_baseline = state["untracked_baseline_sha256"]
    if any(
        snapshot.untracked_hashes.get(path) != digest
        for path, digest in original_baseline.items()
        if not _is_generated_python_bytecode_path(path)
    ):
        raise RunnerError("Checkpoint adoption blocked: a pre-existing untracked file changed or disappeared.")


def _is_full_object_id(value: str) -> bool:
    return len(value) in {40, 64} and all(character in "0123456789abcdef" for character in value)


def adopt_current_state(
    root: Path,
    manifest: TaskManifest,
    confirmation_token: str,
) -> tuple[Path, dict[str, Any], tuple[str, ...]]:
    state_file, state, adopted_paths, snapshot, current_token = preview_current_state_adoption(root, manifest)
    if confirmation_token != current_token:
        raise RunnerError("Worktree changed after the adoption preview; review a fresh preview before confirming.")
    stable_baseline = [
        path for path in state["untracked_baseline"] if not _is_generated_python_bytecode_path(path)
    ]
    state["untracked_baseline"] = stable_baseline
    state["untracked_baseline_sha256"] = {
        path: state["untracked_baseline_sha256"][path] for path in stable_baseline
    }
    state["git_state_sha256"] = snapshot.state_sha256
    state["last_step"] = "operator_adopt"
    state["last_result"] = "current_worktree_accepted"
    write_checkpoint(state_file, state)
    return state_file, state, adopted_paths


def write_checkpoint(path: Path, state: dict[str, Any], *, exclusive: bool = False) -> None:
    encoded = (json.dumps(state, ensure_ascii=False, sort_keys=True, indent=2) + "\n").encode("utf-8")
    temp_name: str | None = None
    try:
        path.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
        os.chmod(path.parent, 0o700)
        with tempfile.NamedTemporaryFile(dir=path.parent, prefix=".state-", delete=False) as temp:
            temp_name = temp.name
            temp.write(encoded)
            temp.flush()
            os.fsync(temp.fileno())
        os.chmod(temp_name, stat.S_IRUSR | stat.S_IWUSR)
        if exclusive:
            os.link(temp_name, path)
            os.unlink(temp_name)
        else:
            os.replace(temp_name, path)
    except FileExistsError as error:
        if temp_name is not None:
            try:
                os.unlink(temp_name)
            except OSError:
                pass
        raise RunnerError("A task-sequence checkpoint already exists.") from error
    except OSError as error:
        if temp_name is not None:
            try:
                os.unlink(temp_name)
            except OSError:
                pass
        raise RunnerError("Unable to write the task-sequence checkpoint atomically.") from error


def _git_state_digest(root: Path, untracked_hashes: dict[str, str]) -> str:
    tracked_diff = _git(root, ["diff", "--binary", "HEAD", "--"], check=False)
    if tracked_diff.returncode != 0:
        raise RunnerError("Unable to fingerprint tracked Git changes.")
    digest = hashlib.sha256()
    digest.update(b"tracked\0")
    digest.update(tracked_diff.stdout)
    digest.update(b"\0untracked\0")

    for relative_path, file_hash in sorted(untracked_hashes.items()):
        digest.update(os.fsencode(relative_path))
        digest.update(b"\0")
        digest.update(file_hash.encode("ascii"))
        digest.update(b"\0")
    return digest.hexdigest()


def _is_generated_python_bytecode_path(relative_path: str) -> bool:
    path = PurePosixPath(relative_path)
    return "__pycache__" in path.parts and path.suffix == ".pyc"


def _hash_untracked_path(path: Path) -> str:
    digest = hashlib.sha256()
    try:
        file_stat = path.lstat()
        if stat.S_ISREG(file_stat.st_mode):
            digest.update(b"file\0")
            with path.open("rb") as content:
                for chunk in iter(lambda: content.read(1024 * 1024), b""):
                    digest.update(chunk)
        elif stat.S_ISLNK(file_stat.st_mode):
            digest.update(b"symlink\0")
            digest.update(os.fsencode(os.readlink(path)))
        else:
            raise RunnerError("Cannot checkpoint a non-regular untracked path.")
    except OSError as error:
        raise RunnerError("Unable to fingerprint an untracked Git path.") from error
    return digest.hexdigest()


def _credential_free_remote_url(url: str) -> str:
    parsed = urlsplit(url)
    sensitive_query_names = {"token", "access_token", "password", "passwd", "auth", "key"}
    scheme = parsed.scheme.lower()
    if parsed.password is not None or (
        parsed.username is not None and scheme not in {"ssh", ""}
    ):
        raise RunnerError("A Git remote URL contains embedded credentials; configure credential-manager auth instead.")
    if scheme == "" and "@" in url and ":" in url.split("@", 1)[0]:
        raise RunnerError("A Git remote URL contains embedded credentials; configure credential-manager auth instead.")
    if any(name.lower() in sensitive_query_names for name, _ in parse_qsl(parsed.query, keep_blank_values=True)):
        raise RunnerError("A Git remote URL contains a credential-like query parameter.")
    return url


def _remote_urls(root: Path, remote: str, *, push: bool) -> tuple[str, ...]:
    arguments = ["remote", "get-url", "--all"]
    if push:
        arguments.append("--push")
    arguments.append(remote)
    result = _git(root, arguments, check=False)
    if result.returncode != 0:
        raise RunnerError("Unable to inspect a configured Git remote safely.")
    return tuple(line for line in result.stdout.decode().splitlines() if line)


def _git(root: Path, args: list[str], check: bool = True) -> subprocess.CompletedProcess[bytes]:
    environment = os.environ.copy()
    environment["GIT_TERMINAL_PROMPT"] = "0"
    environment["GIT_OPTIONAL_LOCKS"] = "0"
    try:
        result = subprocess.run(
            ["git", *args],
            cwd=root,
            env=environment,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            check=False,
        )
    except OSError as error:
        raise RunnerError("Git is unavailable or could not be executed.") from error
    if check and result.returncode != 0:
        raise RunnerError("A read-only Git inspection command failed.")
    return result
