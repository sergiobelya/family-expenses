from __future__ import annotations

import json
import os
import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from typing import Any
from unittest.mock import patch


ROOT = Path(__file__).resolve().parents[3]
sys.path.insert(0, str(ROOT / "tools" / "task-sequence-runner"))

from execution import (
    JunieInvocationResult,
    WorkflowError,
    _create_git_write_guard,
    _build_agent_environment,
    _run_junie,
    _run_child_process,
    execute_task_workflow,
    parse_junie_output,
)
from git_state import CHECKPOINT_VERSION, checkpoint_path, inspect_git, write_checkpoint
from manifest import load_manifest


class ExecutionTest(unittest.TestCase):
    def setUp(self) -> None:
        self.temp = tempfile.TemporaryDirectory(prefix="task-sequence-execution-", dir=ROOT / "var")
        self.root = Path(self.temp.name) / "repo"
        self.root.mkdir()
        self._git("init", "--quiet")
        self._git("config", "user.name", "Task Runner Test")
        self._git("config", "user.email", "runner-test@example.invalid")
        backlog_dir = self.root / "docs" / "tasks"
        backlog_dir.mkdir(parents=True)
        (backlog_dir / "queue.md").write_text(
            "- [ ] **TST-01 — Runner task**\n  - Depends on: none.\n",
            encoding="utf-8",
        )
        self.manifest_path = self.root / "manifest.json"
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
        self._git("add", "docs/tasks/queue.md", "manifest.json")
        self._git("commit", "--quiet", "-m", "initial")
        remote = Path(self.temp.name) / "remote.git"
        subprocess.run(["git", "init", "--bare", "--quiet", str(remote)], check=True)
        self._git("remote", "add", "origin", str(remote))
        self._git("checkout", "--quiet", "-b", "task/tst-01-runner-task")
        self.manifest = load_manifest(self.manifest_path, self.root)
        self.checkpoint_file, self.state = self._create_execution_checkpoint()

    def tearDown(self) -> None:
        self.temp.cleanup()

    def _git(self, *args: str) -> str:
        result = subprocess.run(
            ["git", *args],
            cwd=self.root,
            check=True,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            text=True,
        )
        return result.stdout.strip()

    def _create_execution_checkpoint(self) -> tuple[Path, dict[str, Any]]:
        snapshot = inspect_git(self.root)
        state: dict[str, Any] = {
            "version": CHECKPOINT_VERSION,
            "repository_root": str(self.root.resolve()),
            "manifest_sha256": self.manifest.sha256,
            "task_index": 0,
            "phase": "implement",
            "branch": snapshot.branch,
            "push_remote": snapshot.push_remote,
            "remote_fingerprints": snapshot.remote_fingerprints,
            "expected_head": snapshot.head,
            "git_state_sha256": snapshot.state_sha256,
            "untracked_baseline": list(snapshot.untracked_files),
            "untracked_baseline_sha256": snapshot.untracked_hashes,
            "task_id": "TST-01",
            "target_branch": None,
            "target_task_index": None,
            "check_status": "not_started",
            "review_cycle": 0,
            "pending_findings": [],
            "scoped_paths": [],
            "commit_message": None,
            "last_step": "branch",
            "last_result": "branch_created",
        }
        checkpoint = checkpoint_path(self.root, self.manifest.sha256)
        write_checkpoint(checkpoint, state)

        return checkpoint, state

    @staticmethod
    def _implementation_result() -> dict[str, Any]:
        return {
            "status": "completed",
            "task_id": "TST-01",
            "summary": "Implemented task.",
            "commit_type": "feat",
            "decisions": [],
            "follow_ups": [],
        }

    @staticmethod
    def _review_result(findings: list[dict[str, Any]]) -> dict[str, Any]:
        return {
            "status": "reviewed",
            "task_id": "TST-01",
            "requirements_status": "satisfied",
            "findings": findings,
        }

    def test_first_review_fixes_all_findings_then_allows_only_minor_findings(self) -> None:
        calls: list[str] = []
        review_count = 0

        def fake_agent(root: Path, task: Any, prompt: str, phase: str, attempt: int, output_dir: Path, timeout: int) -> dict[str, Any]:
            nonlocal review_count
            calls.append(phase)
            if phase == "review":
                review_count += 1
                if review_count == 1:
                    return self._review_result(
                        [{
                            "severity": "P3",
                            "critical": False,
                            "file": "src/Example.php",
                            "line": 12,
                            "description": "first-cycle finding",
                        }]
                    )
                return self._review_result(
                    [{
                        "severity": "P3",
                        "critical": False,
                        "file": "src/Example.php",
                        "line": 12,
                        "description": "non-critical follow-up",
                    }]
                )
            return self._implementation_result()

        verify_calls: list[int] = []

        def fake_verify(root: Path, timeout: int) -> int:
            verify_calls.append(timeout)
            return 0

        result = execute_task_workflow(
            self.root,
            self.manifest,
            self.checkpoint_file,
            self.state,
            agent_invoker=fake_agent,
            verify_invoker=fake_verify,
        )

        self.assertEqual(["implement", "review", "implement-fix", "review"], calls)
        self.assertEqual(2, len(verify_calls))
        self.assertEqual("review_passed", result["last_result"])
        self.assertEqual(2, result["review_cycle"])
        self.assertEqual([], result["pending_findings"])

    def test_critical_review_finding_requires_fix_and_re_review(self) -> None:
        calls: list[str] = []
        review_count = 0

        def fake_agent(root: Path, task: Any, prompt: str, phase: str, attempt: int, output_dir: Path, timeout: int) -> dict[str, Any]:
            nonlocal review_count
            calls.append(phase)
            if phase == "review":
                review_count += 1
                if review_count == 1:
                    return self._review_result(
                        [{
                            "severity": "P2",
                            "critical": True,
                            "file": "src/Example.php",
                            "line": 9,
                            "description": "sensitive detail must not be stored in audit log",
                        }]
                    )
                return self._review_result([])
            return self._implementation_result()

        result = execute_task_workflow(
            self.root,
            self.manifest,
            self.checkpoint_file,
            self.state,
            agent_invoker=fake_agent,
            verify_invoker=lambda root, timeout: 0,
        )

        self.assertEqual(["implement", "review", "implement-fix", "review"], calls)
        self.assertEqual("review_passed", result["last_result"])
        audit_log = (self.checkpoint_file.parent / "events.jsonl").read_text(encoding="utf-8")
        self.assertNotIn("sensitive detail", audit_log)

    def test_verification_failure_is_checkpointed_and_stops_before_review(self) -> None:
        calls: list[str] = []

        def fake_agent(root: Path, task: Any, prompt: str, phase: str, attempt: int, output_dir: Path, timeout: int) -> dict[str, Any]:
            calls.append(phase)
            return self._implementation_result()

        with self.assertRaisesRegex(WorkflowError, "composer verify failed"):
            execute_task_workflow(
                self.root,
                self.manifest,
                self.checkpoint_file,
                self.state,
                agent_invoker=fake_agent,
                verify_invoker=lambda root, timeout: 1,
            )

        saved = json.loads(self.checkpoint_file.read_text(encoding="utf-8"))
        self.assertEqual(["implement"], calls)
        self.assertEqual("verify", saved["phase"])
        self.assertEqual("failed", saved["check_status"])
        self.assertEqual("verify_failed", saved["last_result"])

    def test_implementation_markdown_summary_is_accepted_with_manifest_commit_type(self) -> None:
        summary = (
            "TST-01 is implemented with the requested changes.\n\n"
            "### Changes\n"
            "- Added the task behavior and regression coverage.\n\n"
            "### Verification\n"
            "- Runner tests passed.\n"
        )
        phases: list[str] = []

        def fake_agent(
            root: Path,
            task: Any,
            prompt: str,
            phase: str,
            attempt: int,
            output_dir: Path,
            timeout: int,
        ) -> dict[str, Any] | str:
            phases.append(phase)
            return self._review_result([]) if phase == "review" else summary

        result = execute_task_workflow(
            self.root,
            self.manifest,
            self.checkpoint_file,
            self.state,
            agent_invoker=fake_agent,
            verify_invoker=lambda root, timeout: 0,
        )

        self.assertEqual(["implement", "review"], phases)
        self.assertEqual("review_passed", result["last_result"])
        self.assertEqual("feat", result["commit_type"])

    def test_incomplete_implementation_markdown_is_rejected(self) -> None:
        with self.assertRaisesRegex(WorkflowError, "completed Markdown summary"):
            execute_task_workflow(
                self.root,
                self.manifest,
                self.checkpoint_file,
                self.state,
                agent_invoker=lambda *args: "TST-01 is done, but no verification section is present.",
                verify_invoker=lambda root, timeout: 0,
            )

    def test_junie_cli_result_wrapper_matches_confirmed_poc(self) -> None:
        result = self._implementation_result()
        output = self.root / "junie-result.json"
        output.write_text(
            json.dumps(
                {
                    "sessionId": "session-test",
                    "taskName": "Harmless task",
                    "result": json.dumps(result),
                    "changes": [],
                    "llmUsage": [],
                }
            ),
            encoding="utf-8",
        )

        self.assertEqual(result, parse_junie_output(output))

    def test_junie_cli_result_accepts_one_json_code_fence(self) -> None:
        result = self._implementation_result()
        output = self.root / "junie-fenced-result.json"
        output.write_text(
            json.dumps(
                {
                    "sessionId": "session-test",
                    "taskName": "Harmless task",
                    "result": f"```json\n{json.dumps(result)}\n```",
                    "changes": [],
                    "llmUsage": [],
                }
            ),
            encoding="utf-8",
        )

        self.assertEqual(result, parse_junie_output(output))

    def test_junie_cli_implementation_result_accepts_skill_markdown_summary(self) -> None:
        summary = (
            "TST-01 is implemented.\n\n"
            "### Changes\n"
            "- Added the requested behavior.\n\n"
            "### Verification\n"
            "- Checks passed."
        )
        output = self.root / "junie-markdown-result.json"
        output.write_text(
            json.dumps(
                {
                    "sessionId": "session-test",
                    "taskName": "Runner task",
                    "result": summary,
                    "changes": [],
                    "llmUsage": [],
                }
            ),
            encoding="utf-8",
        )

        self.assertEqual(summary, parse_junie_output(output, "implement"))
        with self.assertRaisesRegex(WorkflowError, "not machine-readable JSON"):
            parse_junie_output(output, "review")

    def test_fake_junie_cli_uses_confirmed_json_envelope_without_github_tokens(self) -> None:
        fake_cli = self.root / "fake-junie"
        script_lines = [
            "#!/usr/bin/env python3",
            "import json, os, sys",
            "from pathlib import Path",
            "args = sys.argv[1:]",
            "if 'GITHUB_TOKEN' in os.environ or 'GH_TOKEN' in os.environ: raise SystemExit(12)",
            "config = Path(os.environ['GH_CONFIG_DIR'])",
            "if list(config.iterdir()): raise SystemExit(13)",
            "output = Path(args[args.index('--json-output-file') + 1])",
            "task = {'status': 'completed', 'task_id': 'TST-01', 'summary': 'fake result', "
            "'commit_type': 'test', 'decisions': [], 'follow_ups': []}",
            "output.write_text(json.dumps({'sessionId': 'fake-session', 'taskName': 'fake-task', "
            "'result': json.dumps(task), 'changes': [], 'llmUsage': []}), encoding='utf-8')",
        ]
        fake_cli.write_text("\n".join(script_lines) + "\n", encoding="utf-8")
        fake_cli.chmod(0o700)

        with patch.dict(os.environ, {"JUNIE_CLI": str(fake_cli)}):
            result = _run_junie(
                self.root,
                self.manifest.tasks[0],
                "harmless fake-CLI task",
                "implement",
                1,
                self.checkpoint_file.parent,
                30,
            )

        self.assertEqual("completed", result.result["status"])
        self.assertEqual("test", result.result["commit_type"])
        self.assertTrue(result.output_path.is_file())
        self.assertEqual(0o600, result.output_path.stat().st_mode & 0o777)

    def test_successful_task_removes_validated_junie_artifacts(self) -> None:
        artifacts: list[Path] = []

        def fake_agent(
            root: Path,
            task: Any,
            prompt: str,
            phase: str,
            attempt: int,
            output_dir: Path,
            timeout: int,
        ) -> JunieInvocationResult:
            payload = (
                self._review_result([])
                if phase == "review"
                else self._implementation_result()
            )
            artifact_dir = output_dir / "runs" / task.task_id.lower()
            artifact_dir.mkdir(parents=True, exist_ok=True)
            artifact = artifact_dir / f"validated-{phase}-{attempt}.json"
            artifact.write_text(json.dumps(payload), encoding="utf-8")
            artifacts.append(artifact)

            return JunieInvocationResult(payload, artifact)

        result = execute_task_workflow(
            self.root,
            self.manifest,
            self.checkpoint_file,
            self.state,
            agent_invoker=fake_agent,
            verify_invoker=lambda root, timeout: 0,
        )

        self.assertEqual("review_passed", result["last_result"])
        self.assertEqual(2, len(artifacts))
        self.assertTrue(all(not artifact.exists() for artifact in artifacts))

    def test_invalid_task_result_schema_remains_available_for_diagnosis(self) -> None:
        artifact = self.checkpoint_file.parent / "runs" / "tst-01" / "invalid-result.json"
        artifact.parent.mkdir(parents=True, exist_ok=True)
        artifact.write_text('{"status":"incomplete"}', encoding="utf-8")

        def fake_agent(
            root: Path,
            task: Any,
            prompt: str,
            phase: str,
            attempt: int,
            output_dir: Path,
            timeout: int,
        ) -> JunieInvocationResult:
            return JunieInvocationResult({"status": "incomplete"}, artifact)

        with self.assertRaisesRegex(WorkflowError, "required JSON schema"):
            execute_task_workflow(
                self.root,
                self.manifest,
                self.checkpoint_file,
                self.state,
                agent_invoker=fake_agent,
                verify_invoker=lambda root, timeout: 0,
            )

        self.assertTrue(artifact.is_file())

    def test_junie_nonzero_exit_preserves_private_result_artifact(self) -> None:
        fake_cli = self.root / "fake-junie-failure"
        fake_cli.write_text(
            "#!/usr/bin/env python3\n"
            "import sys\n"
            "from pathlib import Path\n"
            "args = sys.argv[1:]\n"
            "output = Path(args[args.index('--json-output-file') + 1])\n"
            "output.write_text('{partial result', encoding='utf-8')\n"
            "raise SystemExit(17)\n",
            encoding="utf-8",
        )
        fake_cli.chmod(0o700)

        with patch.dict(os.environ, {"JUNIE_CLI": str(fake_cli)}):
            with self.assertRaisesRegex(WorkflowError, "result artifact retained"):
                _run_junie(
                    self.root,
                    self.manifest.tasks[0],
                    "fake failing task",
                    "review",
                    1,
                    self.checkpoint_file.parent,
                    30,
                )

        artifacts = list((self.checkpoint_file.parent / "runs" / "tst-01").glob("review-1-*.json"))
        self.assertEqual(1, len(artifacts))
        self.assertEqual("{partial result", artifacts[0].read_text(encoding="utf-8"))
        self.assertEqual(0o600, artifacts[0].stat().st_mode & 0o777)

    def test_junie_non_json_task_result_is_preserved_for_diagnosis(self) -> None:
        fake_cli = self.root / "fake-junie-non-json-result"
        fake_cli.write_text(
            "#!/usr/bin/env python3\n"
            "import json, sys\n"
            "from pathlib import Path\n"
            "args = sys.argv[1:]\n"
            "output = Path(args[args.index('--json-output-file') + 1])\n"
            "envelope = {'sessionId': 'fake-session', 'taskName': 'fake-review', "
            "'result': 'Review findings were returned as prose.', 'changes': [], 'llmUsage': []}\n"
            "output.write_text(json.dumps(envelope), encoding='utf-8')\n",
            encoding="utf-8",
        )
        fake_cli.chmod(0o700)

        with patch.dict(os.environ, {"JUNIE_CLI": str(fake_cli)}):
            with self.assertRaisesRegex(WorkflowError, "result artifact retained"):
                _run_junie(
                    self.root,
                    self.manifest.tasks[0],
                    "fake review task",
                    "review",
                    2,
                    self.checkpoint_file.parent,
                    30,
                )

        artifacts = list((self.checkpoint_file.parent / "runs" / "tst-01").glob("review-2-*.json"))
        self.assertEqual(1, len(artifacts))
        envelope = json.loads(artifacts[0].read_text(encoding="utf-8"))
        self.assertEqual("Review findings were returned as prose.", envelope["result"])
        self.assertEqual(0o600, artifacts[0].stat().st_mode & 0o777)

    def test_agent_git_guard_allows_reads_and_blocks_repository_writes(self) -> None:
        guard = _create_git_write_guard(self.checkpoint_file.parent)
        environment = os.environ.copy()
        environment["PATH"] = str(guard) + os.pathsep + environment.get("PATH", "")
        try:
            status = subprocess.run(
                ["git", "status", "--short"],
                cwd=self.root,
                env=environment,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                check=False,
            )
            branch_listing = subprocess.run(
                ["git", "branch", "--show-current"],
                cwd=self.root,
                env=environment,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                check=False,
            )
            destructive_branch_listing = subprocess.run(
                ["git", "branch", "--list", "-D", "task/tst-01-runner-task"],
                cwd=self.root,
                env=environment,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                check=False,
            )
            create_branch = subprocess.run(
                ["git", "branch", "agent-created-branch"],
                cwd=self.root,
                env=environment,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                check=False,
            )
            diff_to_file = subprocess.run(
                ["git", "diff", "--output", "agent-diff.txt"],
                cwd=self.root,
                env=environment,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                check=False,
            )
            commit = subprocess.run(
                ["git", "commit", "--allow-empty", "-m", "agent must not commit"],
                cwd=self.root,
                env=environment,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                check=False,
            )
            push = subprocess.run(
                ["git", "push", "origin", "HEAD"],
                cwd=self.root,
                env=environment,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                check=False,
            )
        finally:
            shutil.rmtree(guard, ignore_errors=True)

        self.assertEqual(0, status.returncode)
        self.assertEqual(0, branch_listing.returncode)
        self.assertEqual(97, destructive_branch_listing.returncode)
        self.assertEqual(97, create_branch.returncode)
        self.assertEqual(97, commit.returncode)
        self.assertEqual(97, push.returncode)
        self.assertEqual(97, diff_to_file.returncode)
        self.assertFalse((self.root / "agent-diff.txt").exists())

    def test_timeout_terminates_child_process_group(self) -> None:
        with self.assertRaisesRegex(WorkflowError, "configured timeout"):
            _run_child_process(
                [sys.executable, "-c", "import time; time.sleep(30)"],
                cwd=self.root,
                env=os.environ.copy(),
                timeout=0.05,
                timeout_message="Process exceeded configured timeout.",
            )

    def test_agent_environment_drops_auth_tokens_but_keeps_local_cli_context(self) -> None:
        guard = self.root / "guard"
        environment = _build_agent_environment(
            {
                "PATH": "/usr/bin",
                "HOME": "/Users/example",
                "JUNIE_API_KEY": "poc-junie-secret",
                "GITHUB_TOKEN": "github-secret",
                "TELEGRAM_BOT_TOKEN": "telegram-secret",
                "AWS_ACCESS_KEY_ID": "aws-secret",
                "SSH_AUTH_SOCK": "/tmp/ssh-agent.sock",
            },
            guard,
        )

        self.assertNotIn("JUNIE_API_KEY", environment)
        self.assertNotIn("GITHUB_TOKEN", environment)
        self.assertNotIn("TELEGRAM_BOT_TOKEN", environment)
        self.assertNotIn("AWS_ACCESS_KEY_ID", environment)
        self.assertNotIn("SSH_AUTH_SOCK", environment)
        self.assertTrue(environment["PATH"].startswith(str(guard) + os.pathsep))
        self.assertNotIn("GH_TOKEN", environment)
        self.assertEqual(0o700, Path(environment["GH_CONFIG_DIR"]).stat().st_mode & 0o777)
        self.assertEqual("", environment["GIT_CONFIG_VALUE_0"])


if __name__ == "__main__":
    unittest.main()
