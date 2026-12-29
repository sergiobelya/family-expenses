from __future__ import annotations

import json
import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from typing import Any


ROOT = Path(__file__).resolve().parents[3]
sys.path.insert(0, str(ROOT / "tools" / "task-sequence-runner"))

from execution import WorkflowError, execute_task_workflow
from git_operations import (
    GitWorkflowError,
    _git_environment,
    commit_task,
    push_task,
    run_sequence,
    start_or_resume_task_branch,
)
from git_state import create_initial_checkpoint, inspect_git, validate_resume, write_checkpoint
from manifest import load_manifest


class GitOperationsTest(unittest.TestCase):
    def setUp(self) -> None:
        self.temp = tempfile.TemporaryDirectory(prefix="task-sequence-operations-", dir=ROOT / "var")
        self.temp_root = Path(self.temp.name)
        self.root = self.temp_root / "repo"
        self.root.mkdir()
        self.remote = self.temp_root / "remote.git"
        self._git("init", "--quiet")
        self._git("config", "user.name", "Task Sequence Test")
        self._git("config", "user.email", "sequence-test@example.invalid")
        (self.root / "docs" / "tasks").mkdir(parents=True)
        self.backlog = self.root / "docs" / "tasks" / "queue.md"
        self.backlog.write_text(
            "- [ ] **TST-01 — First task**\n  - Depends on: none.\n"
            "- [ ] **TST-02 — Second task**\n  - Depends on: TST-01.\n",
            encoding="utf-8",
        )
        self.manifest_path = self.root / "sequence.json"
        self._write_manifest(two_tasks=True)
        (self.root / "local-notes.txt").write_text("preserve baseline", encoding="utf-8")
        self._git("add", "docs/tasks/queue.md", "sequence.json")
        self._git("commit", "--quiet", "-m", "initial")
        subprocess.run(["git", "init", "--bare", "--quiet", str(self.remote)], check=True)
        self._git("remote", "add", "origin", str(self.remote))
        self.manifest = load_manifest(self.manifest_path, self.root)
        self.checkpoint_file, self.state = create_initial_checkpoint(self.root, self.manifest)

    def tearDown(self) -> None:
        self.temp.cleanup()

    def _git(self, *args: str, check: bool = True) -> str:
        result = subprocess.run(
            ["git", *args],
            cwd=self.root,
            check=False,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            text=True,
        )
        if check and result.returncode != 0:
            raise AssertionError(f"Git test helper failed: {args!r}: {result.stderr}")
        return result.stdout.strip()

    def _write_manifest(self, *, two_tasks: bool) -> None:
        tasks: list[dict[str, Any]] = [
            {
                "id": "TST-01",
                "backlog": "docs/tasks/queue.md",
                "slug": "first-task",
                "depends_on": [],
            }
        ]
        if two_tasks:
            tasks.append(
                {
                    "id": "TST-02",
                    "backlog": "docs/tasks/queue.md",
                    "slug": "second-task",
                    "depends_on": ["TST-01"],
                }
            )
        self.manifest_path.write_text(json.dumps({"version": 1, "tasks": tasks}), encoding="utf-8")

    def _agent(self, root: Path, task: Any, prompt: str, phase: str, attempt: int, output_dir: Path, timeout: int) -> dict[str, Any]:
        if phase in {"implement", "implement-fix"}:
            contents = self.backlog.read_text(encoding="utf-8")
            contents = contents.replace(f"- [ ] **{task.task_id} —", f"- [x] **{task.task_id} —", 1)
            self.backlog.write_text(contents, encoding="utf-8")
            (root / f"result-{task.task_id}.txt").write_text(f"done:{task.task_id}", encoding="utf-8")
            return {
                "status": "completed",
                "task_id": task.task_id,
                "summary": "Completed the requested task.",
                "commit_type": "feat",
                "decisions": [],
                "follow_ups": [],
            }
        if phase == "review":
            return {
                "status": "reviewed",
                "task_id": task.task_id,
                "requirements_status": "satisfied",
                "findings": [],
            }
        raise AssertionError(f"Unexpected fake-agent phase: {phase}")

    @staticmethod
    def _verify(root: Path, timeout: int) -> int:
        return 0

    def test_two_task_sequence_commits_and_pushes_branch_chain_without_baseline_file(self) -> None:
        base_head = self._git("rev-parse", "HEAD")
        state = run_sequence(
            self.root,
            self.manifest,
            self.checkpoint_file,
            self.state,
            agent_invoker=self._agent,
            verify_invoker=self._verify,
        )

        first = self._git("rev-parse", "refs/heads/task/tst-01-first-task")
        second = self._git("rev-parse", "refs/heads/task/tst-02-second-task")
        first_parent = self._git("rev-parse", f"{first}^")
        second_parent = self._git("rev-parse", f"{second}^")
        first_files = self._git("diff-tree", "--no-commit-id", "--name-only", "-r", first).splitlines()
        second_message = self._git("show", "-s", "--format=%B", second)
        remote_first = subprocess.run(
            ["git", "--git-dir", str(self.remote), "rev-parse", "refs/heads/task/tst-01-first-task"],
            check=True,
            stdout=subprocess.PIPE,
            text=True,
        ).stdout.strip()
        remote_second = subprocess.run(
            ["git", "--git-dir", str(self.remote), "rev-parse", "refs/heads/task/tst-02-second-task"],
            check=True,
            stdout=subprocess.PIPE,
            text=True,
        ).stdout.strip()

        self.assertEqual("sequence_complete", state["phase"])
        self.assertEqual(2, state["task_index"])
        self.assertEqual(base_head, first_parent)
        self.assertEqual(first, second_parent)
        self.assertEqual(first, remote_first)
        self.assertEqual(second, remote_second)
        self.assertNotIn("local-notes.txt", first_files)
        self.assertIn("Co-authored-by: Junie <junie@jetbrains.com>", second_message)
        self.assertTrue((self.root / "local-notes.txt").is_file())
        self.assertEqual("task/tst-02-second-task", self._git("branch", "--show-current"))

    def test_verify_failure_never_commits_or_pushes(self) -> None:
        base_head = self._git("rev-parse", "HEAD")

        with self.assertRaisesRegex(WorkflowError, "composer verify failed"):
            run_sequence(
                self.root,
                self.manifest,
                self.checkpoint_file,
                self.state,
                agent_invoker=self._agent,
                verify_invoker=lambda root, timeout: 1,
            )

        self.assertEqual(base_head, self._git("rev-parse", "HEAD"))
        saved = json.loads(self.checkpoint_file.read_text(encoding="utf-8"))
        self.assertEqual("verify", saved["phase"])
        self.assertEqual("failed", saved["check_status"])
        remote_refs = subprocess.run(
            ["git", "--git-dir", str(self.remote), "show-ref"],
            check=False,
            stdout=subprocess.PIPE,
            text=True,
        )
        self.assertEqual("", remote_refs.stdout.strip())

    def test_existing_remote_branch_is_never_reused(self) -> None:
        branch_ref = "refs/heads/task/tst-01-first-task"
        base_branch = self._git("branch", "--show-current")
        self._git("push", "origin", f"{self.state['expected_head']}:{branch_ref}")

        with self.assertRaisesRegex(GitWorkflowError, "already exists on the remote"):
            start_or_resume_task_branch(self.root, self.manifest, self.checkpoint_file, self.state)

        self.assertEqual(base_branch, self._git("branch", "--show-current"))
        self.assertEqual(self.state["expected_head"], self._git("rev-parse", "HEAD"))
        self.assertFalse(self._git("branch", "--list", "task/tst-01-first-task"))

    def test_remote_branch_collision_checks_pushurl_not_fetch_url(self) -> None:
        fetch_remote = self.temp_root / "fetch-only.git"
        push_remote = self.temp_root / "push-target.git"
        subprocess.run(["git", "init", "--bare", "--quiet", str(fetch_remote)], check=True)
        subprocess.run(["git", "init", "--bare", "--quiet", str(push_remote)], check=True)
        self._git("remote", "set-url", "origin", str(fetch_remote))
        self._git("remote", "set-url", "--push", "origin", str(push_remote))
        state = json.loads(self.checkpoint_file.read_text(encoding="utf-8"))
        state["remote_fingerprints"] = inspect_git(self.root).remote_fingerprints
        write_checkpoint(self.checkpoint_file, state)
        self.state = state
        self._git("push", "origin", f"{self.state['expected_head']}:refs/heads/task/tst-01-first-task")

        with self.assertRaisesRegex(GitWorkflowError, "already exists on the remote"):
            start_or_resume_task_branch(self.root, self.manifest, self.checkpoint_file, self.state)

        self.assertEqual(self.state["expected_head"], self._git("rev-parse", "HEAD"))
        self.assertFalse(self._git("branch", "--list", "task/tst-01-first-task"))

    def test_runner_commit_environment_preserves_global_git_identity(self) -> None:
        global_config = self.temp_root / "global.gitconfig"
        global_config.write_text(
            "[user]\n\tname = Global Test Identity\n\temail = global-test@example.invalid\n",
            encoding="utf-8",
        )
        result = subprocess.run(
            ["git", "var", "GIT_AUTHOR_IDENT"],
            cwd=self.temp_root,
            env=_git_environment() | {"GIT_CONFIG_GLOBAL": str(global_config)},
            check=True,
            stdout=subprocess.PIPE,
            text=True,
        )

        self.assertIn("Global Test Identity", result.stdout)
        self.assertIn("global-test@example.invalid", result.stdout)

    def test_branch_intent_recovers_after_git_switch_before_checkpoint_update(self) -> None:
        branch = self.manifest.tasks[0].branch_name
        state = dict(self.state)
        state.update(
            {
                "phase": "branch",
                "target_branch": branch,
                "target_task_index": 0,
                "last_step": "branch",
                "last_result": "branch_creation_pending",
            }
        )
        write_checkpoint(self.checkpoint_file, state)
        self._git("switch", "--create", branch, state["expected_head"])

        resumed = start_or_resume_task_branch(self.root, self.manifest, self.checkpoint_file, state)

        self.assertEqual("implement", resumed["phase"])
        self.assertEqual(branch, self._git("branch", "--show-current"))
        self.assertEqual(state["expected_head"], self._git("rev-parse", "HEAD"))

    def test_commit_is_recovered_if_process_stops_before_push_checkpoint(self) -> None:
        state = start_or_resume_task_branch(self.root, self.manifest, self.checkpoint_file, self.state)
        state = execute_task_workflow(
            self.root,
            self.manifest,
            self.checkpoint_file,
            state,
            agent_invoker=self._agent,
            verify_invoker=self._verify,
        )
        current_manifest = load_manifest(self.manifest_path, self.root)
        task = current_manifest.tasks[0]
        snapshot = inspect_git(self.root)
        paths = tuple(path for path in snapshot.changed_paths if path not in set(state["untracked_baseline"]))
        self._git("--literal-pathspecs", "add", "--", *paths)
        message = f"{state['commit_type']}: implement {task.task_id} {task.slug}"
        state.update(
            {
                "phase": "commit",
                "scoped_paths": list(paths),
                "commit_message": message,
                "git_state_sha256": inspect_git(self.root).state_sha256,
                "last_step": "commit",
                "last_result": "commit_prepared",
            }
        )
        write_checkpoint(self.checkpoint_file, state)
        self._git(
            "commit",
            "--message",
            message,
            "--trailer",
            "Co-authored-by: Junie <junie@jetbrains.com>",
        )
        recovered_state = validate_resume(self.root, current_manifest)[1]
        pending = commit_task(self.root, current_manifest, self.checkpoint_file, recovered_state)
        finished = push_task(self.root, current_manifest, self.checkpoint_file, pending)

        self.assertEqual("push_pending", pending["phase"])
        self.assertEqual("pushed", finished["phase"])
        self.assertEqual("2", self._git("rev-list", "--count", "HEAD"))

    def test_push_failure_retries_same_commit_without_duplicate(self) -> None:
        state = start_or_resume_task_branch(self.root, self.manifest, self.checkpoint_file, self.state)
        state = execute_task_workflow(
            self.root,
            self.manifest,
            self.checkpoint_file,
            state,
            agent_invoker=self._agent,
            verify_invoker=self._verify,
        )
        current_manifest = load_manifest(self.manifest_path, self.root)
        state = commit_task(self.root, current_manifest, self.checkpoint_file, state)
        commit = self._git("rev-parse", "HEAD")

        shutil.rmtree(self.remote)
        with self.assertRaisesRegex(GitWorkflowError, "push-pending"):
            push_task(self.root, current_manifest, self.checkpoint_file, state)
        pending = validate_resume(self.root, current_manifest)[1]
        self.assertEqual("push_pending", pending["phase"])
        self.assertEqual(commit, pending["expected_head"])

        subprocess.run(["git", "init", "--bare", "--quiet", str(self.remote)], check=True)
        finished = push_task(self.root, current_manifest, self.checkpoint_file, pending)
        self.assertEqual("pushed", finished["phase"])
        self.assertEqual(commit, self._git("rev-parse", "HEAD"))
        self.assertEqual("2", self._git("rev-list", "--count", "HEAD"))
        remote_commit = subprocess.run(
            ["git", "--git-dir", str(self.remote), "rev-parse", "refs/heads/task/tst-01-first-task"],
            check=True,
            stdout=subprocess.PIPE,
            text=True,
        ).stdout.strip()
        self.assertEqual(commit, remote_commit)


if __name__ == "__main__":
    unittest.main()