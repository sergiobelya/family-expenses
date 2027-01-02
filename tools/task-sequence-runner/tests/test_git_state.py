from __future__ import annotations

import hashlib
import io
import json
import subprocess
import sys
import tempfile
import unittest
from contextlib import redirect_stderr, redirect_stdout
from pathlib import Path
from unittest.mock import patch


ROOT = Path(__file__).resolve().parents[3]
sys.path.insert(0, str(ROOT / "tools" / "task-sequence-runner"))

from git_state import (
    RunnerError,
    adopt_current_head,
    adopt_current_state,
    checkpoint_path,
    create_initial_checkpoint,
    inspect_git,
    preview_current_head_adoption,
    preview_current_state_adoption,
    validate_preflight,
    validate_resume,
    write_checkpoint,
)
from manifest import load_manifest
from runner import main
from runner_lock import sequence_lock


class GitStateTest(unittest.TestCase):
    def setUp(self) -> None:
        self.temp = tempfile.TemporaryDirectory(prefix="task-sequence-git-", dir=ROOT / "var")
        self.root = Path(self.temp.name) / "repo"
        self.root.mkdir()
        self._git("init", "--quiet")
        self._git("config", "user.name", "Task Runner Test")
        self._git("config", "user.email", "runner-test@example.invalid")
        task_dir = self.root / "docs" / "tasks"
        task_dir.mkdir(parents=True)
        (task_dir / "queue.md").write_text(
            "- [ ] **TST-01 — Runner task**\n  - Depends on: none.\n",
            encoding="utf-8",
        )
        self.manifest_path = self.root / "manifest.json"
        self._write_manifest()
        self._git("add", "docs/tasks/queue.md", "manifest.json")
        self._git("commit", "--quiet", "-m", "initial")
        bare = Path(self.temp.name) / "remote.git"
        subprocess.run(["git", "init", "--bare", "--quiet", str(bare)], check=True)
        self._git("remote", "add", "origin", str(bare))
        self.manifest = load_manifest(self.manifest_path, self.root)

    def tearDown(self) -> None:
        self.temp.cleanup()

    def _git(self, *args: str) -> str:
        result = subprocess.run(
            ["git", *args], cwd=self.root, check=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True
        )
        return result.stdout.strip()

    def _write_manifest(self) -> None:
        self.manifest_path.write_text(
            json.dumps(
                {
                    "version": 1,
                    "tasks": [
                        {
                            "id": "TST-01",
                            "backlog": "docs/tasks/queue.md",
                            "slug": "runner-task",
                            "depends_on": [],
                        }
                    ],
                }
            ),
            encoding="utf-8",
        )

    def _commit_backlog_change(self, subject: str) -> str:
        (self.root / "docs" / "tasks" / "queue.md").write_text(
            f"- [ ] **TST-01 — {subject}**\n  - Depends on: none.\n",
            encoding="utf-8",
        )
        self._git("add", "docs/tasks/queue.md")
        self._git("commit", "--quiet", "-m", subject)
        return inspect_git(self.root).head

    def test_preflight_captures_untracked_baseline_and_checkpoint_resumes(self) -> None:
        baseline = self.root / "local-notes.txt"
        baseline.write_text("keep this file", encoding="utf-8")
        snapshot = inspect_git(self.root)
        validate_preflight(snapshot, self.manifest)

        state_file, state = create_initial_checkpoint(self.root, self.manifest)
        self.assertIn("local-notes.txt", state["untracked_baseline"])
        self.assertTrue(state_file.is_file())
        self.assertEqual(0o600, state_file.stat().st_mode & 0o777)
        self.assertEqual((state_file, state), validate_resume(self.root, self.manifest))

    def test_distinct_manifests_get_distinct_checkpoints(self) -> None:
        first_checkpoint, _ = create_initial_checkpoint(self.root, self.manifest)
        backlog = self.root / "docs" / "tasks" / "queue.md"
        backlog.write_text("- [x] **TST-01 — Runner task**\n  - Depends on: none.\n", encoding="utf-8")
        self._git("add", "docs/tasks/queue.md")
        self._git("commit", "--quiet", "-m", "complete first sequence")
        snapshot = inspect_git(self.root)
        completed_state = json.loads(first_checkpoint.read_text(encoding="utf-8"))
        completed_state.update(
            {
                "phase": "sequence_complete",
                "task_index": 1,
                "task_id": None,
                "branch": snapshot.branch,
                "expected_head": snapshot.head,
                "git_state_sha256": snapshot.state_sha256,
                "last_step": "sequence_complete",
                "last_result": "all_tasks_pushed",
            }
        )
        from git_state import write_checkpoint

        write_checkpoint(first_checkpoint, completed_state)

        second_backlog = self.root / "docs" / "tasks" / "other.md"
        second_backlog.write_text("- [ ] **TST-03 — Other task**\n  - Depends on: none.\n", encoding="utf-8")
        second_manifest_path = self.root / "second-sequence.json"
        second_manifest_path.write_text(
            json.dumps(
                {
                    "version": 1,
                    "tasks": [
                        {
                            "id": "TST-03",
                            "backlog": "docs/tasks/other.md",
                            "slug": "other-task",
                            "depends_on": [],
                        }
                    ],
                }
            ),
            encoding="utf-8",
        )
        second_manifest = load_manifest(second_manifest_path, self.root)

        second_checkpoint, _ = create_initial_checkpoint(self.root, second_manifest)

        self.assertNotEqual(first_checkpoint, second_checkpoint)
        self.assertTrue(first_checkpoint.is_file())
        self.assertTrue(second_checkpoint.is_file())

    def test_preflight_blocks_tracked_changes_and_existing_task_branch(self) -> None:
        tracked = self.root / "tracked.txt"
        tracked.write_text("committed", encoding="utf-8")
        self._git("add", "tracked.txt")
        self._git("commit", "--quiet", "-m", "add tracked file")
        tracked.write_text("modified", encoding="utf-8")
        with self.assertRaisesRegex(RunnerError, "tracked files"):
            validate_preflight(inspect_git(self.root), self.manifest)

        tracked.write_text("committed", encoding="utf-8")
        self._git("branch", "task/tst-01-runner-task")
        with self.assertRaisesRegex(RunnerError, "branch already exists"):
            validate_preflight(inspect_git(self.root), self.manifest)

    def test_resume_rejects_changed_git_state_and_changed_manifest(self) -> None:
        state_file, _ = create_initial_checkpoint(self.root, self.manifest)
        (self.root / "new-untracked.txt").write_text("new", encoding="utf-8")
        with self.assertRaisesRegex(RunnerError, "working-tree state differs"):
            validate_resume(self.root, self.manifest)

        (self.root / "new-untracked.txt").unlink()
        self.manifest_path.write_text(self.manifest_path.read_text(encoding="utf-8") + "\n", encoding="utf-8")
        changed_manifest = load_manifest(self.manifest_path, self.root)
        self.assertNotEqual(self.manifest.sha256, changed_manifest.sha256)
        with self.assertRaisesRegex(RunnerError, "No task-sequence checkpoint"):
            validate_resume(self.root, changed_manifest)
        self.assertTrue(state_file.is_file())

    def test_resume_rejects_changed_push_target(self) -> None:
        create_initial_checkpoint(self.root, self.manifest)
        other_remote = Path(self.temp.name) / "other-remote.git"
        subprocess.run(["git", "init", "--bare", "--quiet", str(other_remote)], check=True)
        self._git("remote", "set-url", "--push", "origin", str(other_remote))

        with self.assertRaisesRegex(RunnerError, "remote target changed"):
            validate_resume(self.root, self.manifest)

    def test_preflight_rejects_credential_in_remote_url_without_echoing_it(self) -> None:
        secret = "never-print-this-token"
        self._git("remote", "set-url", "origin", f"https://user:{secret}@example.invalid/repo.git")

        with self.assertRaises(RunnerError) as raised:
            inspect_git(self.root)

        self.assertNotIn(secret, str(raised.exception))

    def test_operator_adoption_accepts_task_changes_but_protects_baseline(self) -> None:
        baseline = self.root / "local-notes.txt"
        baseline.write_text("original notes", encoding="utf-8")
        state_file, _ = create_initial_checkpoint(self.root, self.manifest)

        backlog = self.root / "docs" / "tasks" / "queue.md"
        backlog.write_text(
            "- [ ] **TST-01 — Runner task updated**\n  - Depends on: none.\n",
            encoding="utf-8",
        )
        new_task_file = self.root / "task-output.txt"
        new_task_file.write_text("task output", encoding="utf-8")

        _, _, _, _, confirmation_token = preview_current_state_adoption(self.root, self.manifest)
        _, adopted_state, adopted_paths = adopt_current_state(self.root, self.manifest, confirmation_token)

        self.assertEqual(("docs/tasks/queue.md", "task-output.txt"), adopted_paths)
        self.assertEqual("current_worktree_accepted", adopted_state["last_result"])
        self.assertEqual((state_file, adopted_state), validate_resume(self.root, self.manifest))

        baseline.write_text("changed unrelated notes", encoding="utf-8")
        with self.assertRaisesRegex(RunnerError, "pre-existing untracked file changed"):
            adopt_current_state(self.root, self.manifest, confirmation_token)

    def test_operator_adoption_ignores_legacy_python_bytecode_baseline(self) -> None:
        bytecode_path = "tools/task-sequence-runner/__pycache__/module.cpython-312.pyc"
        bytecode = self.root / bytecode_path
        bytecode.parent.mkdir(parents=True)
        original_bytecode = b"initial generated bytecode"
        bytecode.write_bytes(original_bytecode)

        state_file, _ = create_initial_checkpoint(self.root, self.manifest)
        state = json.loads(state_file.read_text(encoding="utf-8"))
        state["untracked_baseline"].append(bytecode_path)
        state["untracked_baseline_sha256"][bytecode_path] = hashlib.sha256(
            b"file\0" + original_bytecode
        ).hexdigest()
        state_file.write_text(json.dumps(state), encoding="utf-8")

        bytecode.write_bytes(b"regenerated bytecode")
        (self.root / "docs" / "tasks" / "queue.md").write_text(
            "- [ ] **TST-01 — Updated task**\n  - Depends on: none.\n",
            encoding="utf-8",
        )
        (self.root / "task-output.txt").write_text("task output", encoding="utf-8")

        _, _, _, _, confirmation_token = preview_current_state_adoption(self.root, self.manifest)
        _, adopted_state, adopted_paths = adopt_current_state(self.root, self.manifest, confirmation_token)

        self.assertEqual(("docs/tasks/queue.md", "task-output.txt"), adopted_paths)
        self.assertNotIn(bytecode_path, adopted_state["untracked_baseline"])
        self.assertNotIn(bytecode_path, adopted_state["untracked_baseline_sha256"])
        before_regeneration = inspect_git(self.root).state_sha256
        bytecode.write_bytes(b"bytecode regenerated again")
        self.assertEqual(before_regeneration, inspect_git(self.root).state_sha256)
        self.assertEqual((state_file, adopted_state), validate_resume(self.root, self.manifest))

    def test_operator_can_preview_and_confirm_descendant_head(self) -> None:
        state_file, initial_state = create_initial_checkpoint(self.root, self.manifest)
        accepted_head = self._commit_backlog_change("Runner fix committed")

        _, _, commits, worktree_paths, snapshot, confirmation_token, baseline_changes = (
            preview_current_head_adoption(self.root, self.manifest)
        )

        self.assertEqual(accepted_head, commits[0]["sha"])
        self.assertEqual(accepted_head, snapshot.head)
        self.assertEqual(("Runner fix committed",), tuple(commit["subject"] for commit in commits))
        self.assertEqual((), worktree_paths)
        self.assertEqual((), baseline_changes)
        self.assertEqual(initial_state, json.loads(state_file.read_text(encoding="utf-8")))

        (
            _,
            adopted_state,
            adopted_commits,
            adopted_paths,
            worktree_matches,
            adopted_baseline_changes,
        ) = adopt_current_head(self.root, self.manifest, confirmation_token)

        self.assertEqual(commits, adopted_commits)
        self.assertEqual((), adopted_paths)
        self.assertEqual((), adopted_baseline_changes)
        self.assertTrue(worktree_matches)
        self.assertEqual(accepted_head, adopted_state["expected_head"])
        self.assertEqual("checkpoint_head_accepted", adopted_state["last_result"])
        self.assertEqual((state_file, adopted_state), validate_resume(self.root, self.manifest))

    def test_head_adoption_accepts_changed_and_deleted_baseline_paths(self) -> None:
        changed_baseline = self.root / "local-notes.txt"
        deleted_baseline = self.root / "operator-data.json"
        changed_baseline.write_text("original notes", encoding="utf-8")
        deleted_baseline.write_text('{"state":"original"}', encoding="utf-8")
        state_file, initial_state = create_initial_checkpoint(self.root, self.manifest)
        accepted_head = self._commit_backlog_change("Runner recovery committed")
        changed_baseline.write_text("updated local notes", encoding="utf-8")
        deleted_baseline.unlink()

        (
            _,
            _,
            commits,
            worktree_paths,
            snapshot,
            confirmation_token,
            baseline_changes,
        ) = preview_current_head_adoption(self.root, self.manifest)

        self.assertEqual(accepted_head, commits[0]["sha"])
        self.assertEqual((), worktree_paths)
        self.assertEqual(
            ["local-notes.txt", "operator-data.json"],
            [change["path"] for change in baseline_changes],
        )
        self.assertEqual(
            ["modified", "deleted"],
            [change["status"] for change in baseline_changes],
        )
        self.assertIsNone(baseline_changes[1]["current_sha256"])
        self.assertEqual(initial_state, json.loads(state_file.read_text(encoding="utf-8")))

        (
            _,
            adopted_state,
            _,
            adopted_paths,
            worktree_matches,
            adopted_baseline_changes,
        ) = adopt_current_head(self.root, self.manifest, confirmation_token)

        self.assertEqual((), adopted_paths)
        self.assertTrue(worktree_matches)
        self.assertEqual(baseline_changes, adopted_baseline_changes)
        self.assertEqual(["local-notes.txt"], adopted_state["untracked_baseline"])
        self.assertEqual(
            snapshot.untracked_hashes["local-notes.txt"],
            adopted_state["untracked_baseline_sha256"]["local-notes.txt"],
        )
        self.assertEqual(accepted_head, adopted_state["expected_head"])
        self.assertEqual((state_file, adopted_state), validate_resume(self.root, self.manifest))
        self.assertIn("?? local-notes.txt", self._git("status", "--short"))

    def test_head_adoption_keeps_other_worktree_changes_for_separate_adoption(self) -> None:
        baseline = self.root / "local-notes.txt"
        baseline.write_text("original notes", encoding="utf-8")
        state_file, _ = create_initial_checkpoint(self.root, self.manifest)
        self._commit_backlog_change("Runner recovery committed")
        baseline.write_text("updated notes", encoding="utf-8")
        task_output = self.root / "task-output.txt"
        task_output.write_text("separate task changes", encoding="utf-8")

        _, _, _, _, _, confirmation_token, baseline_changes = preview_current_head_adoption(
            self.root,
            self.manifest,
        )
        self.assertEqual("modified", baseline_changes[0]["status"])

        _, adopted_state, _, worktree_paths, worktree_matches, _ = adopt_current_head(
            self.root,
            self.manifest,
            confirmation_token,
        )

        self.assertEqual(("task-output.txt",), worktree_paths)
        self.assertFalse(worktree_matches)
        with self.assertRaisesRegex(RunnerError, "working-tree state differs"):
            validate_resume(self.root, self.manifest)

        _, _, paths_to_adopt, _, state_confirmation = preview_current_state_adoption(self.root, self.manifest)
        self.assertEqual(("task-output.txt",), paths_to_adopt)
        _, adopted_state, _ = adopt_current_state(self.root, self.manifest, state_confirmation)
        self.assertEqual((state_file, adopted_state), validate_resume(self.root, self.manifest))

    def test_head_adoption_confirmation_expires_when_worktree_changes(self) -> None:
        baseline = self.root / "operator-notes.txt"
        baseline.write_text("original notes", encoding="utf-8")
        state_file, initial_state = create_initial_checkpoint(self.root, self.manifest)
        self._commit_backlog_change("Runner fix committed")
        baseline.write_text("first preview state", encoding="utf-8")

        _, _, _, worktree_paths, _, confirmation_token, _ = preview_current_head_adoption(
            self.root, self.manifest
        )
        self.assertEqual((), worktree_paths)
        baseline.write_text("changed after preview", encoding="utf-8")

        with self.assertRaisesRegex(RunnerError, "working tree changed after the adoption preview"):
            adopt_current_head(self.root, self.manifest, confirmation_token)

        self.assertEqual(initial_state, json.loads(state_file.read_text(encoding="utf-8")))

    def test_head_adoption_rejects_diverged_history(self) -> None:
        state_file, state = create_initial_checkpoint(self.root, self.manifest)
        original_head = state["expected_head"]
        first_head = self._commit_backlog_change("First local commit")
        state["expected_head"] = first_head
        write_checkpoint(state_file, state)

        self._git("reset", "--hard", original_head)
        alternate_head = self._commit_backlog_change("Different local commit")
        self.assertNotEqual(first_head, alternate_head)

        with self.assertRaisesRegex(RunnerError, "not a descendant"):
            preview_current_head_adoption(self.root, self.manifest)

    def test_checkpoint_is_under_git_metadata(self) -> None:
        state_file, _ = create_initial_checkpoint(self.root, self.manifest)

        git_dir = Path(self._git("rev-parse", "--git-dir"))
        if not git_dir.is_absolute():
            git_dir = self.root / git_dir
        self.assertTrue(state_file.is_relative_to(git_dir.resolve()))

    def test_runner_lock_prevents_parallel_execution(self) -> None:
        with sequence_lock(self.root):
            with self.assertRaisesRegex(RunnerError, "already active"):
                with sequence_lock(self.root):
                    self.fail("A second runner must not enter the critical section.")
            with self.assertRaisesRegex(RunnerError, "already active"):
                with sequence_lock(self.root):
                    self.fail("A failed second acquisition must not release the active runner's lock.")

    def test_dry_run_does_not_create_checkpoint_or_change_git_state(self) -> None:
        checkpoint = checkpoint_path(self.root, self.manifest.sha256)
        before = inspect_git(self.root)
        output = io.StringIO()

        with patch.object(Path, "cwd", return_value=self.root), redirect_stdout(output):
            exit_code = main(["--manifest", str(self.manifest_path), "--dry-run"])

        self.assertEqual(0, exit_code)
        self.assertFalse(checkpoint.exists())
        self.assertIn('"will_access_network": false', output.getvalue())
        self.assertEqual(before.state_sha256, inspect_git(self.root).state_sha256)

    def test_operator_adoption_requires_preview_then_confirmation(self) -> None:
        state_file, initial_state = create_initial_checkpoint(self.root, self.manifest)
        (self.root / "docs" / "tasks" / "queue.md").write_text(
            "- [ ] **TST-01 — Updated task**\n  - Depends on: none.\n",
            encoding="utf-8",
        )
        output = io.StringIO()

        with patch.object(Path, "cwd", return_value=self.root), redirect_stdout(output):
            preview_exit = main(
                ["--manifest", str(self.manifest_path), "--adopt-current-state"]
            )

        preview = json.loads(output.getvalue())
        self.assertEqual(0, preview_exit)
        self.assertFalse(preview["checkpoint_written"])
        self.assertEqual(initial_state["git_state_sha256"], preview["state"]["git_state_sha256"])
        self.assertTrue(preview["paths_to_accept"])
        self.assertEqual(64, len(preview["confirmation_token"]))

        output = io.StringIO()
        with patch.object(Path, "cwd", return_value=self.root), redirect_stdout(output):
            confirm_exit = main(
                [
                    "--manifest",
                    str(self.manifest_path),
                    "--adopt-current-state",
                    "--confirm-adopt",
                    preview["confirmation_token"],
                ]
            )

        confirmed = json.loads(output.getvalue())
        self.assertEqual(0, confirm_exit)
        self.assertEqual("worktree_adopted", confirmed["status"])
        self.assertEqual(confirmed["state"], json.loads(state_file.read_text(encoding="utf-8")))
        self.assertEqual((state_file, confirmed["state"]), validate_resume(self.root, self.manifest))

    def test_head_adoption_cli_requires_preview_then_confirmation(self) -> None:
        baseline = self.root / "operator-notes.txt"
        baseline.write_text("original notes", encoding="utf-8")
        state_file, initial_state = create_initial_checkpoint(self.root, self.manifest)
        accepted_head = self._commit_backlog_change("Runner fix committed")
        baseline.write_text("updated notes", encoding="utf-8")
        output = io.StringIO()

        with patch.object(Path, "cwd", return_value=self.root), redirect_stdout(output):
            preview_exit = main(["--manifest", str(self.manifest_path), "--adopt-current-head"])

        preview = json.loads(output.getvalue())
        self.assertEqual(0, preview_exit)
        self.assertEqual("head_adoption_preview", preview["status"])
        self.assertEqual(initial_state["expected_head"], preview["checkpoint_head"])
        self.assertEqual(accepted_head, preview["current_head"])
        self.assertFalse(preview["checkpoint_written"])
        self.assertEqual("Runner fix committed", preview["commits_to_accept"][0]["subject"])
        self.assertEqual("operator-notes.txt", preview["baseline_changes_to_accept"][0]["path"])
        self.assertEqual("modified", preview["baseline_changes_to_accept"][0]["status"])
        self.assertTrue(preview["working_tree_matches_after_head_adoption"])
        self.assertIn("may be pushed later", preview["warning"])
        self.assertIn("remain untracked", preview["warning"])

        output = io.StringIO()
        with patch.object(Path, "cwd", return_value=self.root), redirect_stdout(output):
            confirm_exit = main(
                [
                    "--manifest",
                    str(self.manifest_path),
                    "--adopt-current-head",
                    "--confirm-head-adopt",
                    preview["confirmation_token"],
                ]
            )

        confirmed = json.loads(output.getvalue())
        self.assertEqual(0, confirm_exit)
        self.assertEqual("checkpoint_head_accepted", confirmed["status"])
        self.assertEqual(preview["baseline_changes_to_accept"], confirmed["accepted_baseline_changes"])
        self.assertEqual(accepted_head, confirmed["state"]["expected_head"])
        self.assertEqual((state_file, confirmed["state"]), validate_resume(self.root, self.manifest))

    def test_head_adoption_rejects_baseline_paths_that_are_now_tracked(self) -> None:
        baseline = self.root / "operator-notes.txt"
        baseline.write_text("original notes", encoding="utf-8")
        create_initial_checkpoint(self.root, self.manifest)
        self._commit_backlog_change("Runner fix committed")
        self._git("add", "operator-notes.txt")

        with self.assertRaisesRegex(RunnerError, "no longer untracked"):
            preview_current_head_adoption(self.root, self.manifest)

    def test_sequence_cancellation_requires_confirmation_and_preserves_git_state(self) -> None:
        state_file, initial_state = create_initial_checkpoint(self.root, self.manifest)
        self._git("checkout", "--quiet", "-b", "task/runner-current")
        changed_file = self.root / "task-output.txt"
        changed_file.write_text("keep this work", encoding="utf-8")
        before = inspect_git(self.root)
        output = io.StringIO()

        with patch.object(Path, "cwd", return_value=self.root), redirect_stdout(output):
            preview_exit = main(["--manifest", str(self.manifest_path), "--cancel"])

        preview = json.loads(output.getvalue())
        self.assertEqual(0, preview_exit)
        self.assertEqual("cancellation_preview", preview["status"])
        self.assertEqual(initial_state["phase"], preview["phase"])
        self.assertNotEqual(preview["checkpoint_branch"], preview["current_branch"])
        self.assertFalse(preview["working_tree_matches_checkpoint"])
        self.assertIn("task-output.txt", preview["working_tree_paths"])
        self.assertFalse(preview["checkpoint_written"])
        self.assertEqual(64, len(preview["confirmation_token"]))
        self.assertEqual(initial_state, json.loads(state_file.read_text(encoding="utf-8")))

        output = io.StringIO()
        with patch.object(Path, "cwd", return_value=self.root), redirect_stdout(output):
            confirm_exit = main(
                [
                    "--manifest",
                    str(self.manifest_path),
                    "--cancel",
                    "--confirm-cancel",
                    preview["confirmation_token"],
                ]
            )

        confirmed = json.loads(output.getvalue())
        self.assertEqual(0, confirm_exit)
        self.assertEqual("sequence_cancelled", confirmed["status"])
        self.assertEqual("sequence_cancelled", confirmed["state"]["phase"])
        self.assertEqual(initial_state["branch"], confirmed["state"]["branch"])
        self.assertEqual(initial_state["expected_head"], confirmed["state"]["expected_head"])
        self.assertEqual(before.branch, inspect_git(self.root).branch)
        self.assertEqual(before.head, inspect_git(self.root).head)
        self.assertEqual(before.state_sha256, inspect_git(self.root).state_sha256)
        self.assertEqual("keep this work", changed_file.read_text(encoding="utf-8"))
        with self.assertRaisesRegex(RunnerError, "was cancelled"):
            validate_resume(self.root, self.manifest)

        second_manifest_path = self.root / "second-manifest.json"
        second_manifest_path.write_text(
            json.dumps(
                {
                    "version": 1,
                    "tasks": [
                        {
                            "id": "TST-01",
                            "backlog": "docs/tasks/queue.md",
                            "slug": "runner-task-second-sequence",
                            "depends_on": [],
                        }
                    ],
                }
            ),
            encoding="utf-8",
        )
        second_manifest = load_manifest(second_manifest_path, self.root)
        second_checkpoint, _ = create_initial_checkpoint(self.root, second_manifest)
        self.assertTrue(second_checkpoint.is_file())

    def test_sequence_cancellation_confirmation_expires_when_git_state_changes(self) -> None:
        state_file, initial_state = create_initial_checkpoint(self.root, self.manifest)
        output = io.StringIO()
        with patch.object(Path, "cwd", return_value=self.root), redirect_stdout(output):
            preview_exit = main(["--manifest", str(self.manifest_path), "--cancel"])
        preview = json.loads(output.getvalue())
        self.assertEqual(0, preview_exit)

        changed_file = self.root / "task-output.txt"
        changed_file.write_text("keep this work", encoding="utf-8")
        output = io.StringIO()
        errors = io.StringIO()
        with patch.object(Path, "cwd", return_value=self.root), redirect_stdout(output), redirect_stderr(errors):
            confirm_exit = main(
                [
                    "--manifest",
                    str(self.manifest_path),
                    "--cancel",
                    "--confirm-cancel",
                    preview["confirmation_token"],
                ]
            )

        self.assertEqual(2, confirm_exit)
        self.assertIn("confirmation token is stale", errors.getvalue())
        self.assertEqual(initial_state, json.loads(state_file.read_text(encoding="utf-8")))
        self.assertEqual("keep this work", changed_file.read_text(encoding="utf-8"))


if __name__ == "__main__":
    unittest.main()
