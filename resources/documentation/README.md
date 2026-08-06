# Documentation manifest

`manifest.json` is Pulsar's internal, schema-versioned package-fact contract for the official
documentation site. It is generated entirely from this checkout and contains no wall-clock, Git,
network, user, or host-path input.

Regenerate and validate it with:

```bash
composer docs:manifest
composer docs:manifest:check
```

Generation validates in memory, stages and revalidates a sibling temporary file, and atomically replaces
only `manifest.json`. Check mode is repository-read-only and reports missing, invalid, or changed bytes.
Both commands require development dependencies and reject symlinked or escaping owned paths.

The `source.revision` is an offline hash of every declared authoritative input. It is intentionally not a
Git commit: embedding the commit that contains a generated file would make the file self-invalidating.
The site ingestion owned by documentation PRD 20 records the selected checkout revision separately when
Git metadata is available.

Schema version 1 permits factual additions and corrections that retain the existing shapes and meanings.
Removing or renaming fields, changing types or meanings, tightening nullability incompatibly, or changing
an interpreted enum requires a new schema version, a migration note here, and coordinated consumer support.
The core package does not ingest the manifest into the site or activate site repository links or figure
vocabulary; those responsibilities remain with PRD 20.
