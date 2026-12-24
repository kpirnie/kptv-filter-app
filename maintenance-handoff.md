# KPTV v2 maintenance handoff

## Database and rollout

A fresh installation imports [assets/schema.sql](assets/schema.sql), then [assets/routine.sql](assets/routine.sql), into an empty MariaDB database. The app account needs the applicable table privileges and EXECUTE on the invoker-security routines. The schema file drops tables. For an existing installation with migration 023 already applied, refresh the routines from the consolidated routine file and check the grants. The routine refresh adds the Xtream EPG channel lookup, restores the fixup routines, and updates the account deletion and export contracts. It also installs the account trigger, which expires old reset links when the email changes and revokes sessions when an account is disabled. The stream table also requires the RemoveOwnedStreams routine for its single and bulk removal actions. Refresh ListOwnedSyncStreamCandidates and ListSyncMissingCandidates to use provider series IDs during reconciliation. Filter editing also uses GetOwnedFilterForUpdate and SaveOwnedStreamFilter.

The earlier incremental migrations live in Git history. The final incremental procedure rollout is recorded in commit 37d30dd and the consolidated files originated in e1f6deb.

## Handoff checklist

| Area | Code and commit evidence |
| --- | --- |
| Ownership and destructive maintenance | Stream and provider ownership checks in e39bb1c, missing-stream scoping in 1a986c5 and e97808c, scoped orphan cleanup in 4b22e77 and 1f99b9d, provider deletion in 7eb41ad and aa255cd. Cleanup accepts user and provider scopes and supports global maintenance when both are omitted. Account deletion uses the transactional routine from the admin table. Stream deletion clears matching episode and missing rows in the same transaction. |
| Schema and access paths | 503eb5f widened hashes and staging fields, c9810b3 made token comparisons exact, 24f11af corrected the failed login counter, and 6952fca added scoped indexes. The consolidated files contain the current schema and routine contracts. |
| DataTables and admin access | 3c12d87 removed duplicated CSRF handling and made admin POST routes require an administrator. 6cc3a36 hashes admin-created passwords, 06201b5 protects self-management, and 489eab2 validates record IDs before dispatch. Provider deletion uses the scoped callbacks. The app checks submitted select values against the configured choices before dispatch. The shared library still builds dynamic filter, sort, list and generic CRUD queries. |
| Accounts, sessions and requests | Login and session updates in 4198613, 31468ff and ce88133. POST logout in d92a61f, reset in 9f6de64 and 854d05d, expiring activation in b6e14c4, CAPTCHA checks in 5b47ff8, and atomic rate windows in bdaac40. The app rate limiter uses the server-supplied client address. Form error redirects constrain the referer to the configured origin. |
| Filters, sync and missing streams | Invalid active filters are rejected during editing, and existing invalid filters fail the run in c88dff1. Incomplete catalogs fail in 121cfda. Missing records reconcile in provider-scoped batches in 9ef44dd. Stream matching and concurrent reconciliation were corrected in a615663, 1eb53bb, c0d0643 and cd5d2c2. |
| Parsing, episodes and metadata | M3U quoted fields and direct-play classification in 8a55def and 05bb18b. Transactional episode reconciliation preserves local IDs in 0f9f524. Group backfill and fixup preserve existing edits in 3cdcefe and ed80048. MariaDB sync, episode and fixup calls were consolidated in 37d30dd. |
| CLI | 1a67e06 scoped maintenance and added failure exit codes. The CLI documents sync modes, provider and account scopes, fixup ignore fields, and debug output. Fatal debug traces omit argument values. MariaDB jobs take a provider run lock before fetching and report a busy provider as a failure so a scheduler can retry without overlapping snapshots. |
| Exports | 4bc32cd, 46bbd26, 66d4807 and 37d30dd established token authentication, provider-scoped lookups and playback type checks. Xtream excludes Other streams in the export routines, uses stable creation timestamps, and derives category keys with the same MariaDB collation used by its filters. The README and FAQs document export tokens, provider IDs and the difference between 24/7 and episode exports. |
| Playback and frontend | 3c12d87 keeps the library's native CSRF path. bf650e9 scopes proxy destinations and redirects, eee04a6 handles streaming timeouts and HEAD/OPTIONS, and 5251965 and b0de751 correct media detection and player disposal. |
| EPG | 4eac237 validates and streams source XML and preserves the last good merged guide. The Xtream controller reads the local merged guide through XMLReader, filters programmes to authorized channel IDs, and returns short EPG data by owned stream ID. The README documents the output path and optional PHP extension. |
| Dependencies and documentation | The app retains the installed KPT integration. The README documents MariaDB setup, routine refresh, CLI status, exports and the guide. Dependency and deployment configuration changes remain separately owned. |

## Follow-up commits after the consolidated rollout

| Area | Commits |
| --- | --- |
| Catalog and episode response validation | 307ae01 bounds decoded provider responses and rejects partial HTTP responses. b0a56e0 validates the catalog shape and episode identifiers. |
| Sync resource use and scope | 0fabe23 rejects ignored options and unmatched explicit scopes. 762736f reduces catalog copies, b43a2b4 preserves known upstream series IDs, 1854f78 aligns CLI database settings, f83f9e5 coordinates concurrent provider runs, and 1230362 splits JSON batches by size as well as row count. |
| Browser actions and forms | 64f9c90 retires unused legacy handlers and restricts request tokens to same-origin requests. 6c41a74 makes stream removal transactional and scoped. f6bea56 validates dropdown values, 6771147 preserves provider costs, and 577ac71 validates active PCRE rules before saving them. |
| Account and session behavior | dabd336 validates authentication cookies and uses generic sign-in errors, 8332c3f returns proper authentication failures for table and player requests, 84654c2 keeps SMTP transcripts out of responses, and 2b1bf61 expires stale account credentials. |
| Exports, playback and guides | c131417 deduplicates XMLTV programme start times across time zones. 0920fbc preserves distinct playlist entries, f6b8474 keeps export credentials out of application route traces, 9166515 handles extensionless playlists, 2710c3e aligns Xtream category keys, and e63b535 uses configured server metadata and validates playback redirects. |

## Remaining decisions and live checks

- A live database review is needed before changing provider cost precision, adding foreign keys or uniqueness constraints, changing episode identity, or dropping indexes. The schema retains manual provider IDs and missing-stream sentinels. The branch does not change how already-active streams are treated when a later sync filter excludes them.
- Confirm the deployed PHP process has XMLReader and can read the merged guide. The checkout does not contain a published guide. The app defaults to a sibling epg.xml and also accepts an absolute epg_path. Match the guide's channel IDs to TVG IDs in the active library.
- The provider form passes decimal costs through the current DataTables validator. General decimal handling, field-level allow_on enforcement, and generic zero-affected-row reporting are upstream library work. Dependency pinning, frontend rebuild settings, and the EPG Compose image and host network require separate changes.
- Live provider sync, authentication, playback, and SQL installation require verification in the deployed environment. PHP syntax and routine caller contract checks can be run from the checkout without touching production data.
