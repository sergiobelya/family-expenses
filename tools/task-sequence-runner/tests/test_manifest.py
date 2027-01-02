from __future__ import annotations

import json
import sys
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[3]
sys.path.insert(0, str(ROOT / "tools" / "task-sequence-runner"))

from manifest import ManifestError, load_manifest


class ManifestTest(unittest.TestCase):
    def setUp(self) -> None:
        self.temp = tempfile.TemporaryDirectory(prefix="task-sequence-manifest-", dir=ROOT / "var")
        self.root = Path(self.temp.name)
        backlog_dir = self.root / "docs" / "tasks"
        backlog_dir.mkdir(parents=True)
        self.backlog = backlog_dir / "queue.md"
        self.backlog.write_text(
            "- [x] **TST-01 — Completed prerequisite**\n"
            "  - Depends on: none.\n"
            "- [ ] **TST-02 — First task**\n"
            "  - Depends on: TST-01.\n"
            "- [ ] **TST-03 — Second task**\n"
            "  - Depends on: TST-02.\n",
            encoding="utf-8",
        )
        self.manifest_path = self.root / "sequence.json"

    def tearDown(self) -> None:
        self.temp.cleanup()

    def write_manifest(
        self,
        tasks: list[dict[str, object]],
        dependency_backlogs: list[str] | None = None,
    ) -> None:
        payload: dict[str, object] = {"version": 1, "tasks": tasks}
        if dependency_backlogs is not None:
            payload["dependency_backlogs"] = dependency_backlogs
        self.manifest_path.write_text(json.dumps(payload), encoding="utf-8")

    def task(self, task_id: str, slug: str, dependencies: list[str]) -> dict[str, object]:
        return {
            "id": task_id,
            "backlog": "docs/tasks/queue.md",
            "slug": slug,
            "depends_on": dependencies,
        }

    def test_accepts_pending_task_with_completed_dependency(self) -> None:
        self.write_manifest([self.task("TST-02", "first-task", ["TST-01"])])

        manifest = load_manifest(self.manifest_path, self.root)

        self.assertEqual("task/tst-02-first-task", manifest.tasks[0].branch_name)
        self.assertEqual(("TST-01",), manifest.tasks[0].depends_on)
        self.assertEqual("feat", manifest.tasks[0].commit_type)
        self.assertEqual(64, len(manifest.sha256))

    def test_accepts_configured_commit_type(self) -> None:
        self.write_manifest(
            [{**self.task("TST-02", "first-task", ["TST-01"]), "commit_type": "fix"}]
        )

        manifest = load_manifest(self.manifest_path, self.root)

        self.assertEqual("fix", manifest.tasks[0].commit_type)

        self.write_manifest(
            [{**self.task("TST-02", "first-task", ["TST-01"]), "commit_type": "unknown"}]
        )
        with self.assertRaisesRegex(ManifestError, "unsupported commit type"):
            load_manifest(self.manifest_path, self.root)

    def test_accepts_manifest_order_for_pending_dependencies(self) -> None:
        self.write_manifest(
            [
                self.task("TST-02", "first-task", ["TST-01"]),
                self.task("TST-03", "second-task", ["TST-02"]),
            ]
        )

        self.assertEqual(2, len(load_manifest(self.manifest_path, self.root).tasks))

    def test_accepts_completed_dependency_from_explicit_backlog(self) -> None:
        self.backlog.write_text(
            "- [ ] **TST-02 — Dependent task**\n"
            "  - Depends on: EXT-01.\n",
            encoding="utf-8",
        )
        dependency_backlog = self.root / "docs" / "tasks" / "foundation.md"
        dependency_backlog.write_text(
            "- [x] **EXT-01 — Completed prerequisite**\n"
            "  - Depends on: none.\n",
            encoding="utf-8",
        )
        self.write_manifest(
            [self.task("TST-02", "dependent-task", ["EXT-01"])],
            ["docs/tasks/foundation.md"],
        )

        self.assertEqual(1, len(load_manifest(self.manifest_path, self.root).tasks))

        dependency_backlog.write_text(
            "- [ ] **EXT-01 — Pending prerequisite**\n"
            "  - Depends on: none.\n",
            encoding="utf-8",
        )
        with self.assertRaisesRegex(ManifestError, "pending and missing"):
            load_manifest(self.manifest_path, self.root)

    def test_expands_dependency_ranges_from_backlog(self) -> None:
        self.backlog.write_text(
            "- [x] **TST-01 — First prerequisite**\n  - Depends on: none.\n"
            "- [x] **TST-02 — Second prerequisite**\n  - Depends on: none.\n"
            "- [x] **TST-03 — Third prerequisite**\n  - Depends on: none.\n"
            "- [ ] **TST-04 — Dependent task**\n  - Depends on: TST-01–TST-03.\n",
            encoding="utf-8",
        )
        self.write_manifest([self.task("TST-04", "dependent", ["TST-01", "TST-02", "TST-03"])])

        manifest = load_manifest(self.manifest_path, self.root)

        self.assertEqual(("TST-01", "TST-02", "TST-03"), manifest.tasks[0].depends_on)

    def test_rejects_pending_dependency_not_in_sequence(self) -> None:
        self.backlog.write_text(
            "- [ ] **TST-01 — First task**\n  - Depends on: none.\n"
            "- [ ] **TST-02 — Second task**\n  - Depends on: TST-01.\n",
            encoding="utf-8",
        )
        self.write_manifest([self.task("TST-02", "second-task", ["TST-01"])])

        with self.assertRaisesRegex(ManifestError, "pending and missing"):
            load_manifest(self.manifest_path, self.root)

    def test_records_completed_task_and_rejects_dependency_mismatch(self) -> None:
        self.write_manifest([self.task("TST-01", "completed", [])])
        self.assertTrue(load_manifest(self.manifest_path, self.root).tasks[0].completed)

        self.write_manifest([self.task("TST-02", "first-task", [])])
        with self.assertRaisesRegex(ManifestError, "do not match"):
            load_manifest(self.manifest_path, self.root)

    def test_rejects_unsafe_paths_slugs_and_duplicate_ids(self) -> None:
        self.write_manifest([self.task("TST-02", "../unsafe", ["TST-01"])])
        with self.assertRaisesRegex(ManifestError, "unsafe branch slug"):
            load_manifest(self.manifest_path, self.root)

        self.write_manifest(
            [{**self.task("TST-02", "safe-slug", ["TST-01"]), "backlog": "docs/tasks/../../outside.md"}]
        )
        with self.assertRaisesRegex(ManifestError, "Backlog paths"):
            load_manifest(self.manifest_path, self.root)

        duplicate = self.task("TST-02", "first", ["TST-01"])
        self.write_manifest([duplicate, {**duplicate, "slug": "second"}])
        with self.assertRaisesRegex(ManifestError, "Duplicate task ID"):
            load_manifest(self.manifest_path, self.root)


if __name__ == "__main__":
    unittest.main()