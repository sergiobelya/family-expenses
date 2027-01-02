from __future__ import annotations

import hashlib
import json
import re
from dataclasses import dataclass
from pathlib import Path, PurePosixPath


TASK_ID_PATTERN = r"[A-Z][A-Z0-9]*-\d+[a-z]?"
TASK_ID_RE = re.compile(rf"\b{TASK_ID_PATTERN}\b")
TASK_ID_FULL_RE = re.compile(rf"^{TASK_ID_PATTERN}$")
SLUG_RE = re.compile(r"^[a-z0-9]+(?:-[a-z0-9]+)*$")
COMMIT_TYPES = frozenset(
    {"feat", "fix", "refactor", "docs", "test", "ci", "chore", "perf", "build", "security"}
)
TASK_HEADER_RE = re.compile(
    rf"^\s*-\s+\[(?P<status>[ xX])\]\s+\*\*(?P<id>{TASK_ID_PATTERN})\s+[—–-]"
)
DEPENDS_RE = re.compile(r"^\s*-\s+Depends on:\s*(?P<value>.*)$", re.IGNORECASE)
DEPENDENCY_RANGE_RE = re.compile(
    r"\b(?P<prefix>[A-Z][A-Z0-9]*-)(?P<start>\d+)(?P<start_letter>[a-z]?)"
    r"\s*[–-]\s*(?:(?P<end_prefix>[A-Z][A-Z0-9]*-))?"
    r"(?P<end>\d+)(?P<end_letter>[a-z]?)\b"
)


class ManifestError(ValueError):
    pass


@dataclass(frozen=True)
class TaskSpec:
    task_id: str
    backlog: str
    slug: str
    depends_on: tuple[str, ...]
    completed: bool
    commit_type: str = "feat"

    @property
    def branch_name(self) -> str:
        return f"task/{self.task_id.lower()}-{self.slug}"


@dataclass(frozen=True)
class TaskManifest:
    tasks: tuple[TaskSpec, ...]
    source: Path
    sha256: str


@dataclass(frozen=True)
class BacklogTask:
    task_id: str
    completed: bool
    dependencies: tuple[str, ...]


def load_manifest(manifest_path: Path, repo_root: Path) -> TaskManifest:
    try:
        resolved_manifest = manifest_path.resolve(strict=True)
        resolved_root = repo_root.resolve(strict=True)
        if not resolved_manifest.is_relative_to(resolved_root):
            raise ManifestError("The manifest must be inside the repository.")
        raw = resolved_manifest.read_bytes()
        payload = json.loads(raw)
    except ManifestError:
        raise
    except (OSError, UnicodeDecodeError, json.JSONDecodeError) as error:
        raise ManifestError("The manifest cannot be read as valid UTF-8 JSON.") from error

    if (
        not isinstance(payload, dict)
        or not {"version", "tasks"}.issubset(payload)
        or set(payload) - {"version", "tasks", "dependency_backlogs"}
    ):
        raise ManifestError(
            "The manifest must contain 'version' and 'tasks', and may contain 'dependency_backlogs'."
        )
    if type(payload["version"]) is not int or payload["version"] != 1:
        raise ManifestError("Unsupported manifest version; expected integer version 1.")
    if not isinstance(payload["tasks"], list) or not payload["tasks"]:
        raise ManifestError("The manifest must contain a non-empty ordered 'tasks' array.")
    dependency_backlogs = payload.get("dependency_backlogs", [])
    if not isinstance(dependency_backlogs, list) or any(
        not isinstance(backlog, str) for backlog in dependency_backlogs
    ):
        raise ManifestError("'dependency_backlogs' must be an array of backlog paths.")
    if len(set(dependency_backlogs)) != len(dependency_backlogs):
        raise ManifestError("'dependency_backlogs' must not contain duplicate paths.")

    task_specs: list[TaskSpec] = []
    task_ids: set[str] = set()
    branch_names: set[str] = set()
    backlog_tasks: dict[str, dict[str, BacklogTask]] = {}
    for backlog in dependency_backlogs:
        backlog_tasks[backlog] = parse_backlog(_resolve_backlog_path(backlog, resolved_root))

    for index, item in enumerate(payload["tasks"]):
        required_fields = {"id", "backlog", "slug", "depends_on"}
        if (
            not isinstance(item, dict)
            or not required_fields.issubset(item)
            or set(item) - required_fields - {"commit_type"}
        ):
            raise ManifestError(
                f"Task at index {index} must contain id, backlog, slug, and depends_on; only commit_type is optional."
            )

        task_id = item["id"]
        backlog = item["backlog"]
        slug = item["slug"]
        dependencies = item["depends_on"]
        commit_type = item.get("commit_type", "feat")
        if not isinstance(task_id, str) or not TASK_ID_FULL_RE.fullmatch(task_id):
            raise ManifestError(f"Task at index {index} has an invalid task ID.")
        if task_id in task_ids:
            raise ManifestError(f"Duplicate task ID in manifest: {task_id}.")
        task_ids.add(task_id)
        if not isinstance(slug, str) or len(slug) > 80 or not SLUG_RE.fullmatch(slug):
            raise ManifestError(f"Task {task_id} has an unsafe branch slug.")
        if not isinstance(backlog, str):
            raise ManifestError(f"Task {task_id} backlog path must be a string.")
        backlog_path = _resolve_backlog_path(backlog, resolved_root)
        if not isinstance(dependencies, list) or any(
            not isinstance(dependency, str) or not TASK_ID_FULL_RE.fullmatch(dependency)
            for dependency in dependencies
        ):
            raise ManifestError(f"Task {task_id} dependencies must be an array of task IDs.")
        if len(set(dependencies)) != len(dependencies) or task_id in dependencies:
            raise ManifestError(f"Task {task_id} has duplicate or self dependencies.")
        if not isinstance(commit_type, str) or commit_type not in COMMIT_TYPES:
            raise ManifestError(f"Task {task_id} has an unsupported commit type.")

        if backlog not in backlog_tasks:
            backlog_tasks[backlog] = parse_backlog(backlog_path)
        entry = backlog_tasks[backlog].get(task_id)
        if entry is None:
            raise ManifestError(f"Task {task_id} was not found in {backlog}.")
        if set(entry.dependencies) != set(dependencies):
            raise ManifestError(
                f"Task {task_id} dependencies do not match the backlog entry in {backlog}."
            )

        task_spec = TaskSpec(task_id, backlog, slug, tuple(dependencies), entry.completed, commit_type)
        if task_spec.branch_name in branch_names:
            raise ManifestError(f"Duplicate generated branch name: {task_spec.branch_name}.")
        branch_names.add(task_spec.branch_name)
        task_specs.append(task_spec)

    task_positions = {task.task_id: position for position, task in enumerate(task_specs)}
    all_backlogs: dict[str, BacklogTask] = {}
    for entries in backlog_tasks.values():
        for task_id, entry in entries.items():
            previous_entry = all_backlogs.get(task_id)
            if previous_entry is not None and previous_entry != entry:
                raise ManifestError(f"Task ID {task_id} is ambiguous across referenced backlogs.")
            all_backlogs[task_id] = entry
    for position, task in enumerate(task_specs):
        for dependency in task.depends_on:
            dependency_position = task_positions.get(dependency)
            if dependency_position is not None:
                if dependency_position >= position:
                    raise ManifestError(
                        f"Dependency {dependency} must appear before task {task.task_id}."
                    )
                continue

            completed_dependency = all_backlogs.get(dependency)
            if completed_dependency is None:
                raise ManifestError(
                    f"Dependency {dependency} for {task.task_id} is not present in a referenced backlog."
                )
            if not completed_dependency.completed:
                raise ManifestError(
                    f"Dependency {dependency} for {task.task_id} is pending and missing from the manifest."
                )

    return TaskManifest(tuple(task_specs), resolved_manifest, hashlib.sha256(raw).hexdigest())


def parse_backlog(path: Path) -> dict[str, BacklogTask]:
    try:
        content = path.read_text(encoding="utf-8")
    except (OSError, UnicodeDecodeError) as error:
        raise ManifestError(f"Backlog cannot be read as UTF-8 Markdown: {path.name}.") from error

    parsed: dict[str, BacklogTask] = {}
    current_id: str | None = None
    current_completed = False
    current_dependencies: tuple[str, ...] = ()
    dependency_line_seen = False

    def save_current() -> None:
        if current_id is None:
            return
        if current_id in parsed:
            raise ManifestError(f"Duplicate task ID in backlog: {current_id}.")
        parsed[current_id] = BacklogTask(current_id, current_completed, current_dependencies)

    for line in content.splitlines():
        header = TASK_HEADER_RE.match(line)
        if header is not None:
            save_current()
            current_id = header.group("id")
            current_completed = header.group("status").lower() == "x"
            current_dependencies = ()
            dependency_line_seen = False
            continue

        if current_id is not None:
            dependency_line = DEPENDS_RE.match(line)
            if dependency_line is not None:
                if dependency_line_seen:
                    raise ManifestError(f"Task {current_id} has multiple Depends on lines.")
                dependency_line_seen = True
                current_dependencies = _parse_dependencies(dependency_line.group("value"))

    save_current()
    return parsed


def _parse_dependencies(value: str) -> tuple[str, ...]:
    if value.strip().rstrip(".").lower() == "none":
        return ()

    def expand_range(match: re.Match[str]) -> str:
        prefix = match.group("prefix")
        end_prefix = match.group("end_prefix") or prefix
        start_letter = match.group("start_letter")
        end_letter = match.group("end_letter")
        start = int(match.group("start"))
        end = int(match.group("end"))
        if end_prefix != prefix or start_letter or end_letter or end < start or end - start > 100:
            raise ManifestError("Backlog contains an unsupported dependency range.")
        width = max(len(match.group("start")), len(match.group("end")))
        return ", ".join(f"{prefix}{number:0{width}d}" for number in range(start, end + 1))

    expanded = DEPENDENCY_RANGE_RE.sub(expand_range, value)
    return tuple(dict.fromkeys(TASK_ID_RE.findall(expanded)))


def _resolve_backlog_path(backlog: str, repo_root: Path) -> Path:
    path = PurePosixPath(backlog)
    if path.is_absolute() or ".." in path.parts or path.suffix.lower() != ".md":
        raise ManifestError("Backlog paths must be relative Markdown paths inside docs/tasks/.")
    if len(path.parts) < 3 or path.parts[:2] != ("docs", "tasks"):
        raise ManifestError("Backlog paths must be under docs/tasks/.")

    try:
        resolved = (repo_root / Path(*path.parts)).resolve(strict=True)
    except OSError as error:
        raise ManifestError(f"Backlog file does not exist: {backlog}.") from error
    if not resolved.is_relative_to(repo_root) or not resolved.is_file():
        raise ManifestError(f"Backlog file is not a regular file inside the repository: {backlog}.")
    return resolved
