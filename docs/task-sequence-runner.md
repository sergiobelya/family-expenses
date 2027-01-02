# Task sequence runner

The host-side runner executes only the ordered tasks named in a JSON manifest. It starts a task branch, invokes Junie with the implement/review skills, runs checks in `php-app`, and commits and pushes only after the review gate passes. It does not choose backlog tasks, create pull requests, or merge branches.

## Requirements

- Python 3.10 or newer on the host; do not run the runner inside `php-app`.
- Junie CLI installed and authenticated in the same host account. The runner uses that local login and does not pass API keys to the agent process.
- Docker Compose working for the project, a Git author/committer identity, and a configured push remote. Remote URLs containing credentials are rejected; use SSH or a credential manager instead.
- A clean tracked working tree before the first run. Existing untracked files are recorded as a baseline and are never staged automatically.

## Manifest

Start from `tools/task-sequences/example.json`, replace its example task, and validate the order and dependencies against the referenced backlog. The JSON Schema is `tools/task-sequence-runner/manifest.schema.json`.

Each task entry specifies:

- `id`: task ID as written in the backlog;
- `backlog`: repository-relative Markdown path under `docs/tasks/`;
- `slug`: lowercase branch-name component using letters, digits, and hyphens;
- `depends_on`: the task's complete dependency list from that backlog entry;
- `commit_type`: optional Conventional Commit type, defaulting to `feat`.

Dependencies must either occur earlier in the manifest or already be marked complete in a referenced backlog. If a completed dependency belongs to another backlog, list that file in the optional top-level `dependency_backlogs` array. Pending dependencies must still appear earlier in the manifest, and completed tasks cannot be newly scheduled. The runner rejects duplicate IDs, unsafe paths/slugs, mismatched dependency lists, and ambiguous or unfinished dependencies.

## Run

From the repository root, first inspect the proposed sequence:

```bash
python3 tools/task-sequence-runner/runner.py --manifest tools/task-sequences/example.json --dry-run
```

Review the manifest and dry-run output carefully: `--run` performs real branch creation, commit, and push after every task passes verification and review.

```bash
python3 tools/task-sequence-runner/runner.py --manifest tools/task-sequences/example.json --run
```

To create a checkpoint without starting work, use `--initialize`; to continue an existing sequence, use `--resume` with the same manifest. A second runner for the repository is rejected while a sequence is active. The first task branches from the current `HEAD`; each later task branches from the preceding task's successfully pushed commit.

To abandon an unfinished sequence, first preview its checkpoint and current Git state:

```bash
python3 tools/task-sequence-runner/runner.py --manifest path/to/sequence.json --cancel
```

Review the task, phase, branch, `HEAD`, and worktree paths, then rerun the printed command with `--confirm-cancel TOKEN`. Cancellation marks only that checkpoint as terminal; it does not delete or reset files, branches, commits, or remote refs. Inspect any pending commit or push manually. A cancelled sequence cannot be resumed; a different manifest can be started afterward. The same manifest remains tied to its cancelled checkpoint.

The Junie JSON file is an outer envelope; its `result` field contains the task response as text. For implementation and fix cycles, the runner accepts either the implement skill's Markdown summary with the task ID plus `### Changes` and `### Verification`, or one JSON object (a single fenced `json` block is also accepted). Markdown summaries use the manifest's `commit_type`. Review output remains a strict JSON object; the runner never infers review findings from prose. Missing, malformed, or ambiguous output stops the sequence.

Failed or incomplete output is retained under the checkpoint's `runs/<task-id>/` directory, and the runner prints its path. The directory is private (`0700`) and result files are restricted (`0600`); outputs are removed only after the whole task passes its gate. Each implementation/review cycle uses the skills' contracts; the runner separately invokes `docker compose run --rm php-app composer verify`. The first review cycle fixes all findings; later cycles continue while critical findings remain. A push failure is recorded as push-pending and `--resume` retries the same commit.

## Recovery and safety

Checkpoint and minimal credential-free event records live under the repository's Git metadata, in a directory keyed by the manifest hash. Resume checks the manifest, branch, `HEAD`, worktree fingerprint, remote target, and original untracked-file baseline. It fails closed if any differ.

If the current branch has advanced since the checkpoint, first inspect the intervening commits. HEAD adoption accepts only a descendant on the checkpoint branch (or the saved target branch during branch creation). It also previews modified or deleted files from the original untracked baseline; a baseline path that still exists but is no longer untracked is rejected for separate inspection. Adoption is unavailable while a commit or push is pending, after a task was pushed, or after the sequence has completed:

```bash
python3 tools/task-sequence-runner/runner.py --manifest path/to/sequence.json --adopt-current-head
```

Review every listed commit, baseline change (including old and current fingerprints), and other working-tree path. Accepted commits become ancestors of the task branch; a later push may send commits not already on the remote. The confirmation token is tied to the exact commit range, branch, checkpoint, and complete current Git snapshot. Confirm the new base explicitly:

```bash
python3 tools/task-sequence-runner/runner.py --manifest path/to/sequence.json --adopt-current-head --confirm-head-adopt TOKEN
```

HEAD adoption atomically updates the checkpoint's expected commit and fingerprints for original baseline files that changed or disappeared. Baseline files remain untracked and are never staged by adoption. In the preview, `working_tree_matches_after_head_adoption` indicates whether other worktree paths will still need separate adoption; after confirmation, `working_tree_matches_checkpoint` reports the resulting checkpoint match. Separately preview and confirm any remaining paths:

```bash
python3 tools/task-sequence-runner/runner.py --manifest path/to/sequence.json --adopt-current-state
```

Only after reviewing those paths, repeat the command with the printed token:

```bash
python3 tools/task-sequence-runner/runner.py --manifest path/to/sequence.json --adopt-current-state --confirm-adopt TOKEN
python3 tools/task-sequence-runner/runner.py --manifest path/to/sequence.json --resume
```

Worktree adoption requires the same branch and checkpoint `HEAD`; after HEAD adoption, the accepted baseline fingerprints must match. Its token binds confirmation to the exact previewed worktree state. HEAD adoption requires the current commit to descend from the saved commit and preserves the independent worktree check; divergent history is rejected. If other task/worktree paths remain, adopt them separately only after reviewing their own preview and token.

The runner strips common Git/GitHub credentials from Junie's environment, isolates the GitHub CLI config, and blocks ordinary Git write commands in agent subprocesses. This is defense-in-depth, **not an OS-level sandbox**: Junie still runs as the host user with access to the project and may invoke other local programs. Use only trusted manifests/tasks and do not treat the command wrapper as protection from a malicious task or prompt.

No live Junie task or remote push is part of the runner's automated tests. Test the runner itself on disposable tasks and a local bare remote before using `--run` against a real sequence.
