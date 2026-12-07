# Spec Delta

## ADDED Requirements

### Requirement: Lock files do not outlive their topics
Deleting a topic or purging an expired one SHALL also remove its lock file. Orphaned lock files (no topic file, created more than an hour ago) SHALL be removed by occasional garbage collection, never touching `.create.lock`. Removing a lock file MUST NOT let two writers hold the lock for one topic at the same time: after acquiring a lock, a writer MUST confirm the file it locked is still the lock file on disk, and otherwise retry.

#### Scenario: Deleting a topic removes its lock file
- **GIVEN** topic `scratch-1` exists
- **WHEN** it is deleted
- **THEN** neither `storage/topics/scratch-1.json` nor `storage/locks/scratch-1.lock` exists

#### Scenario: Orphaned lock files are collected
- **GIVEN** `storage/locks/old-topic.lock` was created two hours ago and `old-topic` has no topic file, while `storage/locks/live.lock` belongs to an existing topic
- **WHEN** garbage collection runs
- **THEN** `old-topic.lock` is removed and `live.lock` and `.create.lock` remain

#### Scenario: Writer waiting on a removed lock retries
- **GIVEN** a writer has opened `storage/locks/t.lock` and another process removes that file before the writer locks it
- **WHEN** the writer acquires its lock
- **THEN** it detects the lock file is no longer on disk, retries on a fresh lock file, and its publish is stored

#### Scenario: Concurrent publish and delete stay consistent
- **GIVEN** topic `churn` is being deleted and re-created by concurrent publishes and deletes
- **WHEN** they finish
- **THEN** every stored topic file is valid JSON and nothing is quarantined
