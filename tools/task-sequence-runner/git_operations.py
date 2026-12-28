from __future__ import annotations

import json
import os
import subprocess
import time
from pathlib import Path
from typing import Any

from execution import WorkflowError, _run_child_process, execute_task_workflow
from git_state import GitSnapshot, RunnerError, commit_matches_checkpoint, inspect_git, write_checkpoint
from manifest import TaskManifest, load_manifest


class GitWorkflowError(RunnerError):
    pass


def run_sequence(
    root: Path,
    manifest: TaskManifest,
    checkpoint_file: Path,
    state: dict[str, Any],
    *,
    agent_invoker: Any = None,
    verify_invoker: Any = None,
    max_review_cycles: int = 8,
    timeout_seconds: int = 3600,
) -> dict[str, Any]:
    while state["phase"] != "sequence_complete":
        manifest = load_manifest(manifest.source, root)
        if manifest.sha256 != state["manifest_sha256"]:
            raise GitWorkflowError("The explicit task manifest changed during sequence execution.")
        phase = state["phase"]
        if phase in {"ready", "pushed", "branch"}:
            state = start_or_resume_task_branch(root, manifest, checkpoint_file, state)
            continue
        if phase in {"implement", "verify", "review"}:
            state = execute_task_workflow(
                root,
                manifest,
                checkpoint_file,
                state,
                agent_invoker=agent_invoker,
                verify_invoker=verify_invoker,
                max_review_cycles=max_review_cycles,
                timeout_seconds=timeout_seconds,
            )
            current_manifest = load_manifest(manifest.source, root)
            current_task = current_manifest.tasks[state["task_index"]]
            if not current_task.completed:
                _record_state(
                    root,
                    checkpoint_file,
                    state,
                    phase="review",
                    last_result="backlog_task_not_marked_complete",
                )
                raise GitWorkflowError("The implement skill did not mark the completed backlog task as done.")
            state = commit_task(root, current_manifest, checkpoint_file, state)
            continue
        if phase == "commit":
            state = commit_task(root, manifest, checkpoint_file, state)
            continue
        if phase == "push_pending":
            state = push_task(root, manifest, checkpoint_file, state)
            continue
        raise GitWorkflowError(f"Unsupported task-sequence phase: {phase}.")

    return state


def start_or_resume_task_branch(
    root: Path,
    manifest: TaskManifest,
    checkpoint_file: Path,
    state: dict[str, Any],
) -> dict[str, Any]:
    if state["phase"] == "sequence_complete":
        return state

    if state["phase"] == "pushed":
        next_index = state["task_index"] + 1
        if next_index >= len(manifest.tasks):
            snapshot = _assert_worktree_matches_checkpoint(root, state)
            state.update(
                {
                    "phase": "sequence_complete",
                    "task_index": len(manifest.tasks),
                    "task_id": None,
                    "target_branch": None,
                    "target_task_index": None,
                    "last_step": "sequence_complete",
                    "last_result": "all_tasks_pushed",
                    "branch": snapshot.branch,
                    "expected_head": snapshot.head,
                    "git_state_sha256": snapshot.state_sha256,
                }
            )
            write_checkpoint(checkpoint_file, state)
            _append_event(checkpoint_file, None, "sequence_complete", "all_tasks_pushed")
            return state
        target_index = next_index
    elif state["phase"] == "ready":
        target_index = state["task_index"]
    elif state["phase"] == "branch":
        target_index = state["target_task_index"]
        if target_index is None:
            raise GitWorkflowError("Branch-intent checkpoint has no target task.")
    else:
        raise GitWorkflowError("A task branch can be started only from ready, pushed, or branch phase.")

    task = manifest.tasks[target_index]
    if task.completed:
        raise GitWorkflowError(f"Task {task.task_id} is already complete and will not be re-run.")
    task_positions = {candidate.task_id: candidate for candidate in manifest.tasks}
    if any(
        dependency in task_positions and not task_positions[dependency].completed
        for dependency in task.depends_on
    ):
        raise GitWorkflowError(f"Task {task.task_id} has a prerequisite not yet completed in the manifest.")
    snapshot = _assert_worktree_matches_checkpoint(root, state, allow_branch_intent=state["phase"] == "branch")
    if state["phase"] != "branch":
        if snapshot.tracked_dirty:
            raise GitWorkflowError("Cannot create a task branch while tracked files are dirty.")
        _assert_baseline_untracked_unchanged(snapshot, state)
        _ensure_branch_available(root, state["push_remote"], task.branch_name)
        state = dict(state)
        state.update(
            {
                "phase": "branch",
                "target_branch": task.branch_name,
                "target_task_index": target_index,
                "last_step": "branch",
                "last_result": "branch_creation_pending",
            }
        )
        write_checkpoint(checkpoint_file, state)
        _append_event(checkpoint_file, task.task_id, "branch", "branch_creation_pending")
        snapshot = inspect_git(root)

    if snapshot.branch == task.branch_name:
        if snapshot.head != state["expected_head"] or snapshot.state_sha256 != state["git_state_sha256"]:
            raise GitWorkflowError("The task branch exists at an unexpected Git state; refusing to reuse it.")
    elif snapshot.branch == state["branch"]:
        if snapshot.head != state["expected_head"] or snapshot.state_sha256 != state["git_state_sha256"]:
            raise GitWorkflowError("Base branch changed while task-branch creation was pending.")
        _assert_local_branch_absent(root, task.branch_name)
        _assert_remote_branch_absent(root, state["push_remote"], task.branch_name)
        _git_write(root, ["switch", "--create", task.branch_name, state["expected_head"]])
        snapshot = inspect_git(root)
        if (
            snapshot.branch != task.branch_name
            or snapshot.head != state["expected_head"]
            or snapshot.state_sha256 != state["git_state_sha256"]
        ):
            raise GitWorkflowError("Git did not create the expected task branch from the recorded HEAD.")
    else:
        raise GitWorkflowError("Current branch does not match the saved task-branch intent.")

    _assert_remote_branch_absent(root, state["push_remote"], task.branch_name)
    state = dict(state)
    state.update(
        {
            "task_index": target_index,
            "phase": "implement",
            "branch": snapshot.branch,
            "expected_head": snapshot.head,
            "git_state_sha256": snapshot.state_sha256,
            "task_id": task.task_id,
            "target_branch": None,
            "target_task_index": None,
            "check_status": "not_started",
            "review_cycle": 0,
            "pending_findings": [],
            "commit_type": None,
            "scoped_paths": [],
            "commit_message": None,
            "last_step": "branch",
            "last_result": "branch_created",
        }
    )
    write_checkpoint(checkpoint_file, state)
    _append_event(checkpoint_file, task.task_id, "branch", "branch_created")
    return state


def commit_task(
    root: Path,
    manifest: TaskManifest,
    checkpoint_file: Path,
    state: dict[str, Any],
) -> dict[str, Any]:
    task = manifest.tasks[state["task_index"]]
    if state["phase"] == "review":
        if state["last_result"] != "review_passed" or not task.completed:
            raise GitWorkflowError("Commit is blocked until the review gate passes and the backlog task is complete.")
        snapshot = _assert_worktree_matches_checkpoint(root, state)
        _assert_baseline_untracked_unchanged(snapshot, state)
        if _git_status(root, ["diff", "--cached", "--quiet", "HEAD", "--"]) != 0:
            raise GitWorkflowError("Agent-staged changes are not accepted; the runner stages task files itself.")

        paths = tuple(
            path for path in snapshot.changed_paths if path not in set(state["untracked_baseline"])
        )
        if not paths:
            raise GitWorkflowError("No scoped task changes are available to commit.")
        _git_write(root, ["--literal-pathspecs", "add", "--", *paths])
        staged_paths = _git_path_set(root, ["diff", "--cached", "--name-only", "-z", "--no-renames", "HEAD", "--"])
        if staged_paths != set(paths):
            raise GitWorkflowError("The staged paths do not exactly match the scoped task diff.")
        if _git_status(root, ["diff", "--quiet"]) != 0:
            raise GitWorkflowError("Unstaged changes remain after scoped staging; refusing to commit.")

        commit_type = state["commit_type"]
        if commit_type is None:
            raise GitWorkflowError("No commit type was returned by the completed implement workflow.")
        message = f"{commit_type}: implement {task.task_id} {task.slug}"
        snapshot = inspect_git(root)
        state = dict(state)
        state.update(
            {
                "phase": "commit",
                "scoped_paths": list(paths),
                "commit_message": message,
                "branch": snapshot.branch,
                "expected_head": snapshot.head,
                "git_state_sha256": snapshot.state_sha256,
                "last_step": "commit",
                "last_result": "commit_prepared",
            }
        )
        write_checkpoint(checkpoint_file, state)
        _append_event(checkpoint_file, task.task_id, "commit", "commit_prepared")

    if state["phase"] != "commit":
        raise GitWorkflowError("Commit operation has no matching checkpoint intent.")

    snapshot = inspect_git(root)
    if snapshot.push_remote != state["push_remote"] or snapshot.remote_fingerprints != state["remote_fingerprints"]:
        raise GitWorkflowError("Configured Git remote changed since the checkpoint.")
    if snapshot.head != state["expected_head"]:
        if not commit_matches_checkpoint(root, state, snapshot):
            raise GitWorkflowError("HEAD changed outside the recorded task commit; refusing to continue.")
        return _record_state(
            root,
            checkpoint_file,
            state,
            phase="push_pending",
            last_result="commit_recovered",
            snapshot=snapshot,
        )

    _assert_baseline_untracked_unchanged(snapshot, state)
    staged_paths = _git_path_set(root, ["diff", "--cached", "--name-only", "-z", "--no-renames", "HEAD", "--"])
    if staged_paths != set(state["scoped_paths"]) or _git_status(root, ["diff", "--quiet"]) != 0:
        raise GitWorkflowError("Staged diff no longer matches the saved task commit intent.")

    result = _git_write(
        root,
        [
            "commit",
            "--message",
            state["commit_message"],
            "--trailer",
            "Co-authored-by: Junie <junie@jetbrains.com>",
        ],
        timeout=600,
        allow_failure=True,
    )
    if result != 0:
        snapshot = inspect_git(root)
        if snapshot.head != state["expected_head"] and commit_matches_checkpoint(root, state, snapshot):
            return _record_state(
                root,
                checkpoint_file,
                state,
                phase="push_pending",
                last_result="commit_recovered_after_hook_failure",
                snapshot=snapshot,
            )
        if snapshot.head != state["expected_head"]:
            state = dict(state)
            state["last_result"] = "commit_failed_after_unexpected_head_change"
            write_checkpoint(checkpoint_file, state)
            _append_event(checkpoint_file, task.task_id, "commit", state["last_result"])
            raise GitWorkflowError("HEAD changed during a failed commit; manual review is required, push is blocked.")
        _record_state(root, checkpoint_file, state, phase="commit", last_result="commit_failed", snapshot=snapshot)
        raise GitWorkflowError(f"Scoped commit failed with exit code {result}; task sequence stopped.")

    snapshot = inspect_git(root)
    if not commit_matches_checkpoint(root, state, snapshot):
        _record_state(
            root,
            checkpoint_file,
            state,
            phase="commit",
            last_result="commit_scope_validation_failed",
            snapshot=snapshot,
        )
        raise GitWorkflowError("Created commit does not match the saved task scope; push is blocked.")
    return _record_state(
        root,
        checkpoint_file,
        state,
        phase="push_pending",
        last_result="commit_created",
        snapshot=snapshot,
    )


def push_task(
    root: Path,
    manifest: TaskManifest,
    checkpoint_file: Path,
    state: dict[str, Any],
) -> dict[str, Any]:
    if state["phase"] != "push_pending":
        raise GitWorkflowError("Only a push-pending task commit can be pushed.")
    task = manifest.tasks[state["task_index"]]
    snapshot = _assert_worktree_matches_checkpoint(root, state)
    _assert_baseline_untracked_unchanged(snapshot, state)
    if snapshot.tracked_dirty or set(snapshot.untracked_files) != set(state["untracked_baseline"]):
        raise GitWorkflowError("Push is blocked while task changes remain outside the recorded commit.")
    result = _git_write(
        root,
        ["push", "--set-upstream", state["push_remote"], task.branch_name],
        timeout=600,
        allow_failure=True,
    )
    if result != 0:
        _record_state(root, checkpoint_file, state, phase="push_pending", last_result="push_failed", snapshot=snapshot)
        raise GitWorkflowError(f"Push failed with exit code {result}; task remains push-pending.")
    return _record_state(root, checkpoint_file, state, phase="pushed", last_result="push_confirmed", snapshot=snapshot)


def _ensure_branch_available(root: Path, remote: str, branch: str) -> None:
    _assert_local_branch_absent(root, branch)
    _assert_remote_branch_absent(root, remote, branch)


def _assert_local_branch_absent(root: Path, branch: str) -> None:
    result = _git_capture(root, ["show-ref", "--verify", "--quiet", f"refs/heads/{branch}"], check=False)
    if result.returncode == 0:
        raise GitWorkflowError(f"Task branch already exists locally and will not be reused: {branch}.")
    if result.returncode != 1:
        raise GitWorkflowError("Unable to verify local task branch availability.")


def _assert_remote_branch_absent(root: Path, remote: str, branch: str) -> None:
    push_url_result = _git_capture(root, ["remote", "get-url", "--push", remote])
    push_url = push_url_result.stdout.decode().strip()
    result = _git_capture(
        root,
        ["ls-remote", "--heads", push_url, f"refs/heads/{branch}"],
        check=False,
        timeout=60,
    )
    if result.returncode != 0:
        raise GitWorkflowError("Unable to check remote task branch; no branch was created or pushed.")
    if result.stdout:
        raise GitWorkflowError(f"Task branch already exists on the remote and will not be reused: {branch}.")


def _assert_worktree_matches_checkpoint(
    root: Path,
    state: dict[str, Any],
    *,
    allow_branch_intent: bool = False,
) -> GitSnapshot:
    snapshot = inspect_git(root)
    if snapshot.push_remote != state["push_remote"] or snapshot.remote_fingerprints != state["remote_fingerprints"]:
        raise GitWorkflowError("Configured Git remote changed since the checkpoint.")
    allowed_branches = {state["branch"]}
    if allow_branch_intent and state["target_branch"] is not None:
        allowed_branches.add(state["target_branch"])
    if snapshot.branch not in allowed_branches:
        raise GitWorkflowError("Current branch differs from the active checkpoint.")
    if snapshot.head != state["expected_head"] or snapshot.state_sha256 != state["git_state_sha256"]:
        raise GitWorkflowError("Git state differs from the active checkpoint.")
    return snapshot


def _assert_baseline_untracked_unchanged(snapshot: GitSnapshot, state: dict[str, Any]) -> None:
    baseline = state["untracked_baseline_sha256"]
    if any(snapshot.untracked_hashes.get(path) != digest for path, digest in baseline.items()):
        raise GitWorkflowError("A pre-existing untracked file changed or disappeared; refusing to stage task files.")


def _record_state(
    root: Path,
    checkpoint_file: Path,
    state: dict[str, Any],
    *,
    phase: str,
    last_result: str,
    snapshot: GitSnapshot | None = None,
) -> dict[str, Any]:
    if snapshot is None:
        snapshot = inspect_git(root)
    updated = dict(state)
    updated.update(
        {
            "phase": phase,
            "branch": snapshot.branch,
            "expected_head": snapshot.head,
            "git_state_sha256": snapshot.state_sha256,
            "last_step": phase,
            "last_result": last_result,
        }
    )
    write_checkpoint(checkpoint_file, updated)
    _append_event(checkpoint_file, updated.get("task_id"), phase, last_result)
    return updated


def _git_path_set(root: Path, arguments: list[str]) -> set[str]:
    result = _git_capture(root, arguments)
    return {os.fsdecode(path) for path in result.stdout.split(b"\0") if path}


def _git_status(root: Path, arguments: list[str]) -> int:
    return _git_capture(root, arguments, check=False).returncode


def _git_write(
    root: Path,
    arguments: list[str],
    *,
    timeout: int = 120,
    allow_failure: bool = False,
) -> int:
    environment = _git_environment()
    try:
        return_code = _run_child_process(
            ["git", *arguments],
            cwd=root,
            env=environment,
            timeout=timeout,
            timeout_message="A runner-owned Git write operation timed out.",
        )
    except WorkflowError as error:
        raise GitWorkflowError("A runner-owned Git write operation failed or timed out.") from error
    if return_code != 0 and not allow_failure:
        raise GitWorkflowError(f"A runner-owned Git write operation returned exit code {return_code}.")
    return return_code


def _git_capture(
    root: Path,
    arguments: list[str],
    *,
    check: bool = True,
    timeout: int = 60,
) -> subprocess.CompletedProcess[bytes]:
    try:
        result = subprocess.run(
            ["git", *arguments],
            cwd=root,
            env=_git_environment(),
            stdout=subprocess.PIPE,
            stderr=subprocess.DEVNULL,
            timeout=timeout,
            check=False,
        )
    except (OSError, subprocess.TimeoutExpired) as error:
        raise GitWorkflowError("A runner-owned Git inspection failed or timed out.") from error
    if check and result.returncode != 0:
        raise GitWorkflowError("A runner-owned Git inspection command failed.")
    return result


def _git_environment() -> dict[str, str]:
    environment = os.environ.copy()
    environment["GIT_TERMINAL_PROMPT"] = "0"
    environment["GIT_ASKPASS"] = "/usr/bin/false"
    environment["SSH_ASKPASS"] = "/usr/bin/false"
    return environment


def _append_event(checkpoint_file: Path, task_id: str | None, phase: str, result: str) -> None:
    event_path = checkpoint_file.parent / "events.jsonl"
    payload = json.dumps(
        {"at": time.time_ns(), "task_id": task_id, "phase": phase, "result": result},
        separators=(",", ":"),
    )
    try:
        descriptor = os.open(event_path, os.O_APPEND | os.O_CREAT | os.O_WRONLY, 0o600)
        with os.fdopen(descriptor, "a", encoding="utf-8") as file:
            file.write(payload + "\n")
        os.chmod(event_path, 0o600)
    except OSError as error:
        raise GitWorkflowError("Unable to append a credential-free task audit event.") from error
