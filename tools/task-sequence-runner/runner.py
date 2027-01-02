from __future__ import annotations

import argparse
import json
import sys
from pathlib import Path
from typing import Any

from git_state import (
    RunnerError,
    adopt_current_head,
    adopt_current_state,
    cancel_sequence,
    checkpoint_path,
    create_initial_checkpoint,
    discover_repository,
    inspect_git,
    preview_sequence_cancellation,
    preview_current_head_adoption,
    preview_current_state_adoption,
    validate_preflight,
    validate_resume,
)
from git_operations import run_sequence
from manifest import ManifestError, TaskManifest, load_manifest
from runner_lock import sequence_lock


HEAD_ADOPTION_WARNING = (
    "Accepted commits become ancestors of the task branch and may be pushed later; "
    "accepted baseline files remain untracked and are not staged."
)


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Validate and prepare an explicit Junie task sequence.")
    parser.add_argument("--manifest", required=True, help="Path to a task-sequence JSON manifest.")
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument("--dry-run", action="store_true", help="Validate and print the plan without writing or running tools.")
    mode.add_argument("--initialize", action="store_true", help="Create the initial Git-metadata checkpoint.")
    mode.add_argument("--resume", action="store_true", help="Continue the sequence from its validated checkpoint.")
    mode.add_argument("--run", action="store_true", help="Initialize if needed, then run the explicit task sequence.")
    mode.add_argument("--adopt-current-state", action="store_true", help="Preview or explicitly accept the changed worktree in the checkpoint.")
    mode.add_argument("--adopt-current-head", action="store_true", help="Preview or explicitly accept descendant commits in the checkpoint.")
    mode.add_argument("--cancel", action="store_true", help="Preview cancellation or confirm it with --confirm-cancel.")
    parser.add_argument("--confirm-adopt", metavar="TOKEN", help="Confirm only the exact worktree state shown by the adoption preview.")
    parser.add_argument("--confirm-head-adopt", metavar="TOKEN", help="Confirm only the exact descendant commits shown by the HEAD adoption preview.")
    parser.add_argument("--confirm-cancel", metavar="TOKEN", help="Confirm cancellation of the exact checkpoint and Git state shown by preview.")
    parser.add_argument("--timeout-seconds", type=int, default=3600)
    parser.add_argument("--max-review-cycles", type=int, default=8)
    arguments = parser.parse_args(argv)
    if arguments.confirm_adopt is not None and not arguments.adopt_current_state:
        parser.error("--confirm-adopt requires --adopt-current-state")
    if arguments.confirm_head_adopt is not None and not arguments.adopt_current_head:
        parser.error("--confirm-head-adopt requires --adopt-current-head")
    if arguments.confirm_cancel is not None and not arguments.cancel:
        parser.error("--confirm-cancel requires --cancel")
    if arguments.confirm_adopt is not None and arguments.confirm_head_adopt is not None:
        parser.error("--confirm-adopt and --confirm-head-adopt cannot be used together")
    if arguments.confirm_adopt is not None and arguments.confirm_cancel is not None:
        parser.error("--confirm-adopt and --confirm-cancel cannot be used together")
    if arguments.confirm_head_adopt is not None and arguments.confirm_cancel is not None:
        parser.error("--confirm-head-adopt and --confirm-cancel cannot be used together")

    try:
        root = discover_repository(Path.cwd())
        manifest_path = Path(arguments.manifest)
        if not manifest_path.is_absolute():
            manifest_path = root / manifest_path
        manifest = load_manifest(manifest_path, root)

        if arguments.dry_run:
            snapshot = inspect_git(root)
            validate_preflight(snapshot, manifest)
            _print_json(_dry_run_plan(root, manifest, snapshot))
            return 0

        if arguments.initialize:
            with sequence_lock(root):
                state_file, state = create_initial_checkpoint(root, manifest)
            _print_json({"status": "checkpoint_initialized", "checkpoint": _display_path(root, state_file), "state": state})
            return 0

        if arguments.adopt_current_state:
            if arguments.confirm_adopt is not None:
                with sequence_lock(root):
                    state_file, state, changed_paths = adopt_current_state(root, manifest, arguments.confirm_adopt)
                _print_json(
                    {
                        "status": "worktree_adopted",
                        "checkpoint": _display_path(root, state_file),
                        "accepted_paths": list(changed_paths),
                        "state": state,
                    }
                )
            else:
                state_file, state, changed_paths, _, confirmation_token = preview_current_state_adoption(root, manifest)
                _print_json(
                    {
                        "status": "adoption_preview",
                        "checkpoint": _display_path(root, state_file),
                        "paths_to_accept": list(changed_paths),
                        "confirmation_token": confirmation_token,
                        "confirmation_command": f"rerun with --adopt-current-state --confirm-adopt {confirmation_token}",
                        "checkpoint_written": False,
                        "state": state,
                    }
                )
            return 0

        if arguments.adopt_current_head:
            if arguments.confirm_head_adopt is not None:
                with sequence_lock(root):
                    (
                        state_file,
                        state,
                        commits,
                        working_tree_paths,
                        working_tree_matches,
                        baseline_changes,
                    ) = adopt_current_head(root, manifest, arguments.confirm_head_adopt)
                _print_json(
                    {
                        "status": "checkpoint_head_accepted",
                        "checkpoint": _display_path(root, state_file),
                        "accepted_commits": list(commits),
                        "accepted_baseline_changes": list(baseline_changes),
                        "working_tree_paths": list(working_tree_paths),
                        "working_tree_matches_checkpoint": working_tree_matches,
                        "warning": HEAD_ADOPTION_WARNING,
                        "state": state,
                    }
                )
            else:
                (
                    state_file,
                    state,
                    commits,
                    working_tree_paths,
                    snapshot,
                    confirmation_token,
                    baseline_changes,
                ) = preview_current_head_adoption(root, manifest)
                _print_json(
                    {
                        "status": "head_adoption_preview",
                        "checkpoint": _display_path(root, state_file),
                        "checkpoint_head": state["expected_head"],
                        "current_head": snapshot.head,
                        "commits_to_accept": list(commits),
                        "baseline_changes_to_accept": list(baseline_changes),
                        "working_tree_paths": list(working_tree_paths),
                        "working_tree_matches_checkpoint": snapshot.state_sha256 == state["git_state_sha256"],
                        "working_tree_matches_after_head_adoption": not working_tree_paths,
                        "warning": HEAD_ADOPTION_WARNING,
                        "confirmation_token": confirmation_token,
                        "confirmation_command": (
                            "rerun with --adopt-current-head --confirm-head-adopt " + confirmation_token
                        ),
                        "checkpoint_written": False,
                        "state": state,
                    }
                )
            return 0

        if arguments.cancel:
            if arguments.confirm_cancel is not None:
                with sequence_lock(root):
                    state_file, state, cancelled_from_phase = cancel_sequence(
                        root,
                        manifest,
                        arguments.confirm_cancel,
                    )
                _print_json(
                    {
                        "status": "sequence_cancelled",
                        "checkpoint": _display_path(root, state_file),
                        "cancelled_from_phase": cancelled_from_phase,
                        "git_refs_and_worktree_unchanged": True,
                        "state": state,
                    }
                )
            else:
                state_file, state, snapshot, confirmation_token = preview_sequence_cancellation(root, manifest)
                _print_json(
                    {
                        "status": "cancellation_preview",
                        "checkpoint": _display_path(root, state_file),
                        "task_id": state["task_id"],
                        "phase": state["phase"],
                        "checkpoint_branch": state["branch"],
                        "current_branch": snapshot.branch,
                        "checkpoint_head": state["expected_head"],
                        "current_head": snapshot.head,
                        "working_tree_paths": list(snapshot.changed_paths),
                        "working_tree_matches_checkpoint": snapshot.state_sha256 == state["git_state_sha256"],
                        "warning": (
                            "Cancellation closes only this checkpoint. It does not delete or reset files, "
                            "branches, commits, or remote refs; inspect any pending commit/push manually."
                        ),
                        "confirmation_token": confirmation_token,
                        "confirmation_command": (
                            "rerun with --cancel --confirm-cancel " + confirmation_token
                        ),
                        "checkpoint_written": False,
                    }
                )
            return 0

        with sequence_lock(root):
            if arguments.run and not checkpoint_path(root, manifest.sha256).exists():
                state_file, state = create_initial_checkpoint(root, manifest)
            else:
                state_file, state = validate_resume(root, manifest)
            result = run_sequence(
                root,
                manifest,
                state_file,
                state,
                timeout_seconds=arguments.timeout_seconds,
                max_review_cycles=arguments.max_review_cycles,
            )
        _print_json(
            {
                "status": result["last_result"],
                "checkpoint": _display_path(root, state_file),
                "state": result,
            }
        )
        return 0
    except (ManifestError, RunnerError) as error:
        print(f"task-sequence-runner: {error}", file=sys.stderr)
        return 2


def _dry_run_plan(root: Path, manifest: TaskManifest, snapshot: Any) -> dict[str, Any]:
    tasks = []
    for task in manifest.tasks:
        tasks.append(
            {
                "id": task.task_id,
                "backlog": task.backlog,
                "branch": task.branch_name,
                "depends_on": list(task.depends_on),
                "implementation_prompt": (
                    f"Implement {task.task_id} from {task.backlog} using skills/implement/SKILL.md. "
                    "Do not commit or push; the runner owns Git writes."
                ),
                "checks": [
                    "docker compose run --rm php-app composer verify",
                    "conditional checks required by the implement skill and task",
                ],
                "review_prompt": (
                    f"Review only task {task.task_id} using skills/review/SKILL.md; "
                    "report findings and do not edit files."
                ),
                "git_actions_after_gate": [
                    "stage only this task's scoped changes",
                    "create a Conventional Commit with Junie co-author trailer",
                    "push this task branch",
                ],
            }
        )

    return {
        "mode": "dry-run",
        "repository": str(root),
        "base_branch": snapshot.branch,
        "base_head": snapshot.head,
        "remote_names": list(snapshot.remotes),
        "push_remote": snapshot.push_remote,
        "baseline_untracked_paths": list(snapshot.untracked_files),
        "checkpoint_path": _display_path(root, checkpoint_path(root, manifest.sha256)),
        "tasks": tasks,
        "will_run_agent_or_docker": False,
        "will_write_files_or_git": False,
        "will_access_network": False,
    }


def _display_path(root: Path, path: Path) -> str:
    try:
        return str(path.relative_to(root))
    except ValueError:
        return str(path)


def _print_json(payload: dict[str, Any]) -> None:
    print(json.dumps(payload, ensure_ascii=False, indent=2, sort_keys=True))


if __name__ == "__main__":
    raise SystemExit(main())
