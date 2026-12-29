from __future__ import annotations

import fcntl
import os
from contextlib import contextmanager
from pathlib import Path
from typing import Iterator

from git_state import RunnerError, _git


@contextmanager
def sequence_lock(root: Path) -> Iterator[None]:
    result = _git(root, ["rev-parse", "--git-path", "task-sequence-runner/runner.lock"], check=False)
    if result.returncode != 0:
        raise RunnerError("Unable to resolve the runner lock path.")
    lock_path = Path(os.fsdecode(result.stdout).strip())
    if not lock_path.is_absolute():
        lock_path = (root / lock_path).resolve()
    descriptor: int | None = None
    try:
        lock_path.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
        os.chmod(lock_path.parent, 0o700)
        descriptor = os.open(lock_path, os.O_CREAT | os.O_RDWR, 0o600)
        os.chmod(lock_path, 0o600)
    except OSError as error:
        if descriptor is not None:
            os.close(descriptor)
        raise RunnerError("Unable to create the task-sequence lock.") from error

    acquired = False
    try:
        try:
            fcntl.flock(descriptor, fcntl.LOCK_EX | fcntl.LOCK_NB)
            acquired = True
        except BlockingIOError as error:
            raise RunnerError("Another task-sequence runner is already active for this repository.") from error
        yield
    finally:
        try:
            if acquired:
                fcntl.flock(descriptor, fcntl.LOCK_UN)
        finally:
            os.close(descriptor)
