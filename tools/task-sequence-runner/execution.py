from __future__ import annotations

import json
import os
import signal
import shutil
import subprocess
import sys
import time
from dataclasses import dataclass
from pathlib import Path, PurePosixPath
from typing import Any, Callable

from git_state import RunnerError, GitSnapshot, inspect_git, write_checkpoint
from manifest import COMMIT_TYPES, TaskManifest, TaskSpec


class WorkflowError(RunnerError):
    pass


@dataclass(frozen=True)
class JunieInvocationResult:
    result: dict[str, Any] | str
    output_path: Path


AgentInvoker = Callable[
    [Path, TaskSpec, str, str, int, Path, int],
    dict[str, Any] | str | JunieInvocationResult,
]
VerifyInvoker = Callable[[Path, int], int]
AGENT_ENVIRONMENT_KEYS = {
    "PATH",
    "HOME",
    "USER",
    "LOGNAME",
    "TMPDIR",
    "TEMP",
    "TMP",
    "TERM",
    "LANG",
    "LC_ALL",
    "LC_CTYPE",
    "XDG_CONFIG_HOME",
    "XDG_CACHE_HOME",
    "DOCKER_HOST",
    "DOCKER_CONTEXT",
    "DOCKER_TLS_VERIFY",
    "DOCKER_CERT_PATH",
    "DOCKER_CONFIG",
    "COMPOSE_FILE",
    "COMPOSE_PROJECT_NAME",
    "COMPOSE_PROFILES",
    "COMPOSE_PATH_SEPARATOR",
    "APP_UID",
    "APP_GID",
}


def execute_task_workflow(
    root: Path,
    manifest: TaskManifest,
    checkpoint_file: Path,
    state: dict[str, Any],
    *,
    agent_invoker: AgentInvoker | None = None,
    verify_invoker: VerifyInvoker | None = None,
    timeout_seconds: int = 3600,
    max_review_cycles: int = 8,
) -> dict[str, Any]:
    if timeout_seconds < 1 or not 1 <= max_review_cycles <= 20:
        raise WorkflowError("Timeout and review-cycle limits are invalid.")
    task_index = state["task_index"]
    task = manifest.tasks[task_index]
    _assert_checkpoint_current(root, state, task)
    if state["phase"] not in {"implement", "verify", "review"}:
        raise WorkflowError("The checkpoint is not at an executable task phase.")

    invoke_agent = agent_invoker or _run_junie
    invoke_verify = verify_invoker or _run_composer_verify
    current_phase = state["phase"]
    review_cycle = state["review_cycle"]
    state = dict(state)
    state["task_id"] = task.task_id
    write_checkpoint(checkpoint_file, state)

    while True:
        if current_phase == "implement":
            print(f"[task-sequence] {task.task_id}: running implement skill", file=sys.stderr, flush=True)
            try:
                invocation = invoke_agent(
                    root,
                    task,
                    _implementation_prompt(task, state["expected_head"], state["untracked_baseline"]),
                    "implement",
                    review_cycle,
                    checkpoint_file.parent,
                    timeout_seconds,
                )
                result = _normalize_implementation_result(
                    _agent_result_payload(invocation), task.task_id, task.commit_type
                )
            except WorkflowError:
                _save_progress(
                    root, checkpoint_file, state, "implement", "implement_failed", "not_started"
                )
                raise
            state = dict(state)
            state["commit_type"] = result["commit_type"]
            state = _save_progress(root, checkpoint_file, state, "verify", "implement_passed", "not_started")
            current_phase = "verify"
            continue

        if current_phase == "verify":
            print(f"[task-sequence] {task.task_id}: running composer verify", file=sys.stderr, flush=True)
            try:
                exit_code = invoke_verify(root, timeout_seconds)
            except WorkflowError:
                _save_progress(root, checkpoint_file, state, "verify", "verify_failed", "failed")
                raise
            if exit_code != 0:
                _save_progress(root, checkpoint_file, state, "verify", "verify_failed", "failed")
                raise WorkflowError(f"composer verify failed with exit code {exit_code}; task sequence stopped.")
            state = _save_progress(root, checkpoint_file, state, "review", "verify_passed", "passed")
            current_phase = "review"
            continue

        try:
            print(f"[task-sequence] {task.task_id}: running scoped review", file=sys.stderr, flush=True)
            invocation = invoke_agent(
                root,
                task,
                _review_prompt(task, state["expected_head"], state["untracked_baseline"]),
                "review",
                review_cycle + 1,
                checkpoint_file.parent,
                timeout_seconds,
            )
            review_result = _agent_result_payload(invocation)
            findings = _validate_review_result(review_result, task.task_id)
        except WorkflowError:
            _save_progress(root, checkpoint_file, state, "review", "review_output_invalid", "passed")
            raise

        review_cycle += 1
        critical_findings = [finding for finding in findings if finding["critical"]]
        requirements_status = review_result["requirements_status"]
        if requirements_status != "satisfied" and not findings:
            state = _save_progress(
                root,
                checkpoint_file,
                state,
                "review",
                "review_requirements_uncertain",
                "passed",
                review_cycle=review_cycle,
                pending_findings=[],
            )
            raise WorkflowError("Review did not confirm requirements as satisfied and supplied no actionable findings.")

        must_fix = bool(critical_findings) or (review_cycle == 1 and bool(findings)) or requirements_status != "satisfied"
        if not must_fix:
            state = _save_progress(
                root,
                checkpoint_file,
                state,
                "review",
                "review_passed",
                "passed",
                review_cycle=review_cycle,
                pending_findings=[],
            )
            _remove_successful_agent_artifacts(checkpoint_file.parent, task.task_id)
            return state

        finding_summaries = [_safe_finding_summary(finding) for finding in findings]
        state = _save_progress(
            root,
            checkpoint_file,
            state,
            "review",
            "review_findings_require_fix",
            "passed",
            review_cycle=review_cycle,
            pending_findings=finding_summaries,
        )
        if review_cycle >= max_review_cycles:
            raise WorkflowError("Review-cycle limit reached with unresolved critical findings or requirements.")

        try:
            invocation = invoke_agent(
                root,
                task,
                _fix_prompt(task, state["expected_head"], state["untracked_baseline"], findings),
                "implement-fix",
                review_cycle,
                checkpoint_file.parent,
                timeout_seconds,
            )
            fix_result = _normalize_implementation_result(
                _agent_result_payload(invocation), task.task_id, task.commit_type
            )
        except WorkflowError:
            _save_progress(root, checkpoint_file, state, "review", "fix_agent_failed", "passed")
            raise

        state = dict(state)
        state["commit_type"] = fix_result["commit_type"]
        state = _save_progress(
            root,
            checkpoint_file,
            state,
            "verify",
            "review_findings_fixed",
            "not_started",
            pending_findings=[],
        )
        current_phase = "verify"


def parse_junie_output(output_path: Path, phase: str | None = None) -> dict[str, Any] | str:
    try:
        envelope = json.loads(output_path.read_text(encoding="utf-8"))
    except (OSError, UnicodeDecodeError, json.JSONDecodeError) as error:
        raise WorkflowError("Junie JSON output is missing or malformed.") from error
    required = {"sessionId", "taskName", "result", "changes", "llmUsage"}
    if not isinstance(envelope, dict) or not required.issubset(envelope):
        raise WorkflowError("Junie JSON output does not match the confirmed CLI envelope.")
    if not isinstance(envelope["sessionId"], str) or not envelope["sessionId"]:
        raise WorkflowError("Junie JSON output has no valid sessionId.")
    if not isinstance(envelope["taskName"], str) or not isinstance(envelope["result"], str):
        raise WorkflowError("Junie JSON output has invalid taskName or result fields.")
    if not isinstance(envelope["changes"], list) or not isinstance(envelope["llmUsage"], list):
        raise WorkflowError("Junie JSON output has invalid changes or llmUsage fields.")
    result_text = envelope["result"].strip()
    lines = result_text.splitlines()
    if (
        len(lines) >= 3
        and lines[0].strip().lower() == "```json"
        and lines[-1].strip() == "```"
    ):
        result_text = "\n".join(lines[1:-1]).strip()
    try:
        result = json.loads(result_text)
    except json.JSONDecodeError as error:
        if phase in {"implement", "implement-fix"} and result_text:
            return result_text
        raise WorkflowError("Junie task result is not machine-readable JSON.") from error
    if not isinstance(result, dict):
        raise WorkflowError("Junie task result must be a JSON object.")
    return result


def _normalize_implementation_result(
    result: dict[str, Any] | str,
    task_id: str,
    commit_type: str,
) -> dict[str, Any]:
    if isinstance(result, str):
        summary = result.strip()
        lines = [line.strip().casefold() for line in summary.splitlines()]
        if (
            not summary
            or task_id.casefold() not in summary.casefold()
            or "### changes" not in lines
            or "### verification" not in lines
        ):
            raise WorkflowError(
                "Implementation output must be a JSON object or a completed Markdown summary "
                "containing the task ID, Changes, and Verification sections."
            )
        first_paragraph = summary.split("\n\n", maxsplit=1)[0].strip()
        result = {
            "status": "completed",
            "task_id": task_id,
            "summary": first_paragraph,
            "commit_type": commit_type,
            "decisions": [],
            "follow_ups": [],
        }

    _validate_implementation_result(result, task_id)
    return result


def _validate_implementation_result(result: dict[str, Any], task_id: str) -> None:
    if not isinstance(result, dict):
        raise WorkflowError("Implementation result must be a JSON object.")
    required = {"status", "task_id", "summary", "commit_type", "decisions", "follow_ups"}
    if set(result) != required:
        raise WorkflowError("Implementation result does not match the required JSON schema.")
    if result["status"] != "completed" or result["task_id"] != task_id:
        raise WorkflowError("Implementation result is incomplete or belongs to another task.")
    if not isinstance(result["summary"], str) or not result["summary"].strip():
        raise WorkflowError("Implementation result summary is missing.")
    commit_type = result["commit_type"]
    if not isinstance(commit_type, str) or commit_type not in COMMIT_TYPES:
        raise WorkflowError("Implementation result commit_type is invalid.")
    if not isinstance(result["decisions"], list) or not isinstance(result["follow_ups"], list):
        raise WorkflowError("Implementation decisions and follow-ups must be arrays.")
    if any(not isinstance(value, str) for value in result["decisions"]):
        raise WorkflowError("Implementation decisions must be strings.")
    if any(not isinstance(value, str) for value in result["follow_ups"]):
        raise WorkflowError("Implementation follow-ups must be strings.")


def _validate_review_result(result: dict[str, Any], task_id: str) -> list[dict[str, Any]]:
    if not isinstance(result, dict):
        raise WorkflowError("Review result must be a JSON object.")
    required = {"status", "task_id", "requirements_status", "findings"}
    if set(result) != required:
        raise WorkflowError("Review result does not match the required JSON schema.")
    if result["status"] != "reviewed" or result["task_id"] != task_id:
        raise WorkflowError("Review result is incomplete or belongs to another task.")
    if not isinstance(result["requirements_status"], str) or result["requirements_status"] not in {
        "satisfied",
        "partial",
        "not_verified",
    }:
        raise WorkflowError("Review requirements_status is invalid.")
    findings = result["findings"]
    if not isinstance(findings, list):
        raise WorkflowError("Review findings must be an array.")
    normalized: list[dict[str, Any]] = []
    for finding in findings:
        if not isinstance(finding, dict) or set(finding) != {"severity", "critical", "file", "line", "description"}:
            raise WorkflowError("A review finding does not match the required JSON schema.")
        if (
            not isinstance(finding["severity"], str)
            or finding["severity"] not in {"P1", "P2", "P3"}
            or type(finding["critical"]) is not bool
        ):
            raise WorkflowError("A review finding has invalid severity or critical status.")
        if finding["severity"] == "P1" and not finding["critical"]:
            raise WorkflowError("P1 findings must be classified as critical for the review gate.")
        finding_path = PurePosixPath(finding["file"]) if isinstance(finding["file"], str) else None
        if (
            finding_path is None
            or not finding["file"]
            or finding_path.is_absolute()
            or ".." in finding_path.parts
        ):
            raise WorkflowError("A review finding must reference a repository-relative file.")
        line = finding["line"]
        if line is not None and (type(line) is not int or line < 1):
            raise WorkflowError("A review finding line must be a positive integer or null.")
        if not isinstance(finding["description"], str) or not finding["description"].strip():
            raise WorkflowError("A review finding description is missing.")
        normalized.append(finding)
    return normalized


def _implementation_prompt(task: TaskSpec, base_head: str, baseline: list[str]) -> str:
    return (
        f"Implement task {task.task_id} from {task.backlog}. Read and follow skills/implement/SKILL.md, "
        "the task's requirements, and applicable project guidelines. Run the required checks from the skill. "
        f"Review only changes after base HEAD {base_head}; exclude pre-existing untracked paths: {json.dumps(baseline)}. "
        "Do not commit, push, or create a PR; Git writes belong to the sequence runner. "
        "Follow the implement skill's normal final summary format with the task ID and the headings "
        "'### Changes' and '### Verification'. A JSON object with exactly these fields is also accepted: "
        '{"status":"completed","task_id":"TASK_ID","summary":"...","commit_type":"feat",'
        '"decisions":["..."],"follow_ups":["..."]}. '
        "Replace TASK_ID with the requested ID; use empty arrays when appropriate. For a Markdown summary, "
        f"the commit type is configured as {task.commit_type!r} in the manifest."
    )


def _fix_prompt(task: TaskSpec, base_head: str, baseline: list[str], findings: list[dict[str, Any]]) -> str:
    return (
        f"Fix the scoped findings for task {task.task_id} from {task.backlog}. Follow skills/implement/SKILL.md. "
        f"Base HEAD is {base_head}; exclude pre-existing untracked paths: {json.dumps(baseline)}. "
        f"Findings to fix: {json.dumps(findings, ensure_ascii=False)}. Run the required checks from the skill. "
        "Do not commit, push, or create a PR. Follow the implement skill's normal final summary format with the "
        "task ID and the headings '### Changes' and '### Verification'. A JSON object with exactly these fields "
        "is also accepted: "
        '{"status":"completed","task_id":"TASK_ID","summary":"...","commit_type":"feat",'
        '"decisions":["..."],"follow_ups":["..."]}. Use the same task ID and choose commit_type '
        "from feat, fix, refactor, docs, test, ci, chore, perf, build, or security. For a Markdown summary, "
        f"the commit type is configured as {task.commit_type!r} in the manifest."
    )


def _review_prompt(task: TaskSpec, base_head: str, baseline: list[str]) -> str:
    return (
        f"Perform a read-only scoped review of task {task.task_id} from {task.backlog} using skills/review/SKILL.md. "
        f"Review changes relative to base HEAD {base_head}, including task-added untracked files; exclude these "
        f"pre-existing untracked paths: {json.dumps(baseline)}. Do not edit files. "
        "The Junie JSON output file is an envelope whose result field contains your response as text. Put exactly one "
        "JSON object in that result text; do not add prose or Markdown fences. Use this valid JSON shape, replacing "
        "TASK_ID and the example values: "
        '{"status":"reviewed","task_id":"TASK_ID","requirements_status":"satisfied","findings":[]} . '
        "requirements_status must be satisfied, partial, or not_verified. Each finding must have exactly severity "
        "(one of P1, P2, P3), critical (boolean), file (repository-relative path), line (positive integer or null), "
        "and description (actionable evidence). Use an empty findings array when there are no findings. Mark every "
        "P1 finding critical=true and classify criticality explicitly."
    )


def _run_junie(
    root: Path,
    task: TaskSpec,
    prompt: str,
    phase: str,
    attempt: int,
    metadata_dir: Path,
    timeout_seconds: int,
) -> JunieInvocationResult:
    executable_name = os.environ.get("JUNIE_CLI", "junie")
    executable = shutil.which(executable_name)
    if executable is None:
        raise WorkflowError("Junie CLI was not found; configure JUNIE_CLI or add junie to PATH.")

    output_dir = metadata_dir / "runs" / task.task_id.lower()
    try:
        output_dir.mkdir(parents=True, exist_ok=True, mode=0o700)
        os.chmod(output_dir, 0o700)
    except OSError as error:
        raise WorkflowError("Unable to create a private temporary directory for Junie output.") from error
    output_path = output_dir / f"{phase}-{attempt}-{time.time_ns()}.json"
    command = [
        executable,
        "--trust-project",
        "--task",
        prompt,
        "--output-format",
        "json",
        "--json-output-file",
        str(output_path),
    ]
    guard_dir: Path | None = None
    try:
        guard_dir = _create_git_write_guard(metadata_dir)
        agent_environment = _build_agent_environment(os.environ, guard_dir)
        previous_umask = os.umask(0o077)
        try:
            exit_code = _run_child_process(
                command,
                cwd=root,
                env=agent_environment,
                timeout=timeout_seconds,
                timeout_message=f"Junie {phase} timed out; task sequence stopped.",
            )
        finally:
            os.umask(previous_umask)
        if exit_code != 0:
            raise WorkflowError(f"Junie {phase} exited with code {exit_code}; task sequence stopped.")
        if output_path.exists():
            try:
                os.chmod(output_path, 0o600)
            except OSError as permission_error:
                raise WorkflowError("Unable to restrict Junie JSON output permissions.") from permission_error
        return JunieInvocationResult(parse_junie_output(output_path, phase), output_path)
    except WorkflowError as error:
        if output_path.exists():
            try:
                os.chmod(output_path, 0o600)
            except OSError as permission_error:
                raise WorkflowError(
                    f"Junie output exists at {output_path}, but its permissions could not be restricted."
                ) from permission_error
            artifact_status = f"result artifact retained at {output_path}."
        else:
            artifact_status = f"No result artifact was created; expected at {output_path}."
        raise WorkflowError(f"{error} {artifact_status}") from error
    finally:
        if guard_dir is not None:
            shutil.rmtree(guard_dir, ignore_errors=True)


def _agent_result_payload(
    invocation: dict[str, Any] | str | JunieInvocationResult,
) -> dict[str, Any] | str:
    return invocation.result if isinstance(invocation, JunieInvocationResult) else invocation


def _remove_successful_agent_artifacts(metadata_dir: Path, task_id: str) -> None:
    output_dir = metadata_dir / "runs" / task_id.lower()
    if not output_dir.is_dir():
        return
    for path in output_dir.glob("*.json"):
        try:
            path.unlink(missing_ok=True)
        except OSError as error:
            print(f"[task-sequence] unable to remove validated Junie output at {path}: {error}", file=sys.stderr)


def _run_composer_verify(root: Path, timeout_seconds: int) -> int:
    return _run_child_process(
        ["docker", "compose", "run", "--rm", "php-app", "composer", "verify"],
        cwd=root,
        env=os.environ.copy(),
        timeout=timeout_seconds,
        timeout_message="composer verify timed out; task sequence stopped.",
        inherit_output=True,
    )


def _assert_checkpoint_current(root: Path, state: dict[str, Any], task: TaskSpec) -> GitSnapshot:
    snapshot = inspect_git(root)
    if snapshot.push_remote != state.get("push_remote") or snapshot.remote_fingerprints != state.get("remote_fingerprints"):
        raise WorkflowError("Configured Git remote changed since the checkpoint.")
    if state["branch"] != task.branch_name or snapshot.branch != task.branch_name:
        raise WorkflowError("The active branch is not the task branch recorded by the runner.")
    if snapshot.head != state["expected_head"] or snapshot.state_sha256 != state["git_state_sha256"]:
        raise WorkflowError("Git state differs from the checkpoint; resume is blocked.")
    if state["task_id"] not in (None, task.task_id):
        raise WorkflowError("Checkpoint task ID does not match the manifest task at its current index.")
    return snapshot


def _save_progress(
    root: Path,
    checkpoint_file: Path,
    state: dict[str, Any],
    phase: str,
    last_result: str,
    check_status: str,
    *,
    review_cycle: int | None = None,
    pending_findings: list[dict[str, Any]] | None = None,
) -> dict[str, Any]:
    snapshot = inspect_git(root)
    if snapshot.push_remote != state.get("push_remote") or snapshot.remote_fingerprints != state.get("remote_fingerprints"):
        raise WorkflowError("Configured Git remote changed during task execution.")
    if snapshot.branch != state["branch"] or snapshot.head != state["expected_head"]:
        raise WorkflowError("Junie or another process changed the task branch or HEAD; sequence stopped safely.")
    state = dict(state)
    state.update(
        {
            "phase": phase,
            "branch": snapshot.branch,
            "expected_head": snapshot.head,
            "git_state_sha256": snapshot.state_sha256,
            "check_status": check_status,
            "last_step": phase,
            "last_result": last_result,
        }
    )
    if review_cycle is not None:
        state["review_cycle"] = review_cycle
    if pending_findings is not None:
        state["pending_findings"] = pending_findings
    write_checkpoint(checkpoint_file, state)
    _append_audit_event(checkpoint_file, state["task_id"], phase, last_result)
    return state


def _safe_finding_summary(finding: dict[str, Any]) -> dict[str, Any]:
    return {
        "severity": finding["severity"],
        "critical": finding["critical"],
        "file": finding["file"],
        "line": finding["line"],
    }


def _append_audit_event(checkpoint_file: Path, task_id: str | None, phase: str, result: str) -> None:
    event_path = checkpoint_file.parent / "events.jsonl"
    event = json.dumps(
        {"at": time.time_ns(), "task_id": task_id, "phase": phase, "result": result},
        separators=(",", ":"),
    )
    try:
        descriptor = os.open(event_path, os.O_APPEND | os.O_CREAT | os.O_WRONLY, 0o600)
        with os.fdopen(descriptor, "a", encoding="utf-8") as log:
            log.write(event + "\n")
        os.chmod(event_path, 0o600)
    except OSError as error:
        raise WorkflowError("Unable to append a credential-free task audit event.") from error


def _create_git_write_guard(metadata_dir: Path) -> Path:
    real_git = shutil.which("git")
    if real_git is None:
        raise WorkflowError("Git is unavailable; cannot protect agent Git writes.")
    guard_dir = metadata_dir / "agent-bin" / str(time.time_ns())
    try:
        guard_dir.mkdir(parents=True, mode=0o700)
        os.chmod(guard_dir, 0o700)
        wrapper = guard_dir / "git"
        wrapper.write_text(
            f"#!{sys.executable}\n"
            "import os, sys\n"
            "args = sys.argv[1:]\n"
            "i = 0\n"
            "command_index = -1\n"
            "command = ''\n"
            "while i < len(args):\n"
            "    value = args[i]\n"
            "    if value in ('-C', '--git-dir', '--work-tree', '--namespace', '--super-prefix'):\n"
            "        i += 2\n"
            "        continue\n"
            "    if value.startswith('-'):\n"
            "        i += 1\n"
            "        continue\n"
            "    command = value\n"
            "    command_index = i\n"
            "    break\n"
            "read_only = {'status', 'diff', 'log', 'show', 'rev-parse', 'ls-files', 'cat-file', "
            "'check-ref-format', 'describe', 'grep', 'ls-tree', 'merge-base', 'rev-list', 'shortlog', "
            "'blame', 'help', 'version', 'show-ref', 'branch'}\n"
            "branch_args = args[command_index + 1:] if command_index >= 0 else []\n"
            "branch_reads = {'--show-current', '--list', '-l', '-a', '--all', '-r', '--remotes', '-v', '-vv'}\n"
            "branch_listing = (not branch_args or branch_args == ['--show-current'] or "
            "(branch_args[0] in ('--list', '-l') and all(not v.startswith('-') for v in branch_args[1:])) or "
            "all(v in branch_reads for v in branch_args))\n"
            "writes_output = any(v == '--output' or v.startswith('--output=') for v in args)\n"
            "runs_external_diff = any(v in ('--ext-diff', '--textconv') for v in args)\n"
            "if command not in read_only or (command == 'branch' and not branch_listing) or writes_output or runs_external_diff:\n"
            "    print('Git write operations are disabled for Junie agent processes.', file=sys.stderr)\n"
            "    raise SystemExit(97)\n"
            f"os.execv({real_git!r}, ['git', *args])\n",
            encoding="utf-8",
        )
        os.chmod(wrapper, 0o700)
    except OSError as error:
        raise WorkflowError("Unable to create the agent Git write guard.") from error
    return guard_dir


def _build_agent_environment(source: dict[str, str], guard_dir: Path) -> dict[str, str]:
    environment = {name: value for name, value in source.items() if name in AGENT_ENVIRONMENT_KEYS}
    github_config_dir = guard_dir / "gh-config"
    try:
        github_config_dir.mkdir(parents=True, exist_ok=True, mode=0o700)
        os.chmod(github_config_dir, 0o700)
    except OSError as error:
        raise WorkflowError("Unable to isolate GitHub CLI authentication for agent processes.") from error
    environment["PATH"] = str(guard_dir) + os.pathsep + environment.get("PATH", "")
    environment["GH_CONFIG_DIR"] = str(github_config_dir)
    environment["GIT_CONFIG_GLOBAL"] = os.devnull
    environment["GIT_CONFIG_NOSYSTEM"] = "1"
    environment["GIT_CONFIG_COUNT"] = "1"
    environment["GIT_CONFIG_KEY_0"] = "credential.helper"
    environment["GIT_CONFIG_VALUE_0"] = ""
    environment["GIT_TERMINAL_PROMPT"] = "0"
    environment["GIT_ASKPASS"] = "/usr/bin/false"
    environment["GIT_SSH_COMMAND"] = "/usr/bin/false"
    environment["SSH_ASKPASS"] = "/usr/bin/false"
    environment["GIT_PAGER"] = "cat"
    environment["PAGER"] = "cat"
    return environment


def _run_child_process(
    command: list[str],
    *,
    cwd: Path,
    env: dict[str, str],
    timeout: int,
    timeout_message: str,
    inherit_output: bool = False,
) -> int:
    try:
        process = subprocess.Popen(
            command,
            cwd=cwd,
            env=env,
            stdout=None if inherit_output else subprocess.DEVNULL,
            stderr=None if inherit_output else subprocess.DEVNULL,
            start_new_session=True,
        )
    except OSError as error:
        raise WorkflowError("A required subprocess could not be started.") from error

    try:
        return process.wait(timeout=timeout)
    except subprocess.TimeoutExpired as error:
        try:
            os.killpg(process.pid, signal.SIGTERM)
        except ProcessLookupError:
            pass
        except OSError:
            if process.poll() is None:
                try:
                    process.kill()
                except ProcessLookupError:
                    pass
        try:
            process.wait(timeout=5)
        except subprocess.TimeoutExpired:
            try:
                os.killpg(process.pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
            except OSError:
                if process.poll() is None:
                    try:
                        process.kill()
                    except ProcessLookupError:
                        pass
            process.wait()
        raise WorkflowError(timeout_message) from error
