---
id: STORE-005
type: storage
relationships: ["STORE-001", "STORE-002", "STORE-004", "SEARCH-001", "SEARCH-005", "ADMIN-001", "INDEX-001", "PARSE-001"]
implements_with: {"files": ["includes/vector-index/registry.php", "includes/vector-index/adapters/sqlite-buckets/adapter.php", "includes/vector-index/adapters/sqlite-buckets/storage.php", "includes/vector-index/adapters/sqlite-buckets/database.php", "includes/vector-index/adapters/sqlite-buckets/planes.php", "includes/vector-index/adapters/sqlite-buckets/index.php"]}
acceptance_criteria: ["AC-01 Registered descriptor", "AC-02 Read-only probe of a fresh private directory", "AC-03 Read-only probe in public mode", "AC-04 Unsupported environments give a reason", "AC-05 Web-served locations are rejected by canonical path", "AC-06 Unusable live generation is reported, not hidden", "AC-07 Prepare an empty target generation", "AC-08 Public mode creates a protected directory", "AC-09 Readiness status", "AC-10 Failed provisioning keeps the current selection", "AC-11 Activation", "AC-12 Protection files are restored when missing and never overwritten", "AC-13 Repeated replacement", "AC-14 Bucket memberships follow the persisted planes", "AC-15 Concurrent replacement of one post", "AC-16 Validation before commit", "AC-17 Failed replacement keeps fragments and memberships together", "AC-18 Lock timeout and full disk", "AC-19 Empty replacement and repeated deletion", "AC-20 Distinct counts by type", "AC-21 Clear", "AC-22 Export across page boundaries", "AC-23 Corrupt rows fail the batch", "AC-24 Consistent export of one post", "AC-25 Site and generation isolation", "AC-26 Bound values and trusted identifiers", "AC-27 Safe diagnostics", "AC-28 Old generations are kept", "AC-29 Copy from the stock index", "AC-30 Search before SEARCH-005", "AC-31 WordPress database transactions are untouched", "AC-32 Direct web access is denied on Apache", "AC-33 open_basedir is named in the reason", "AC-34 The documented Nginx rule denies direct web access", "AC-35 A relocated generation stays usable"]
---

# STORE-005. SQLite storage for PHP vector buckets

## Status

- Last updated: 2026-12-01
- Related:
  - [STORE-001 · Vector index contract and backend registry](STORE-001.md): registry, shared index contract, target lifecycle and switching protocol.
  - [SEARCH-005 · SQLite bucket retrieval and PHP ranking](SEARCH-005.md): the hyperplane hashing rules this backend applies on write, and retrieval from the files defined here.
  - [STORE-002 · Stock MySQL and PHP scan storage](STORE-002.md): the default `mysql_scan` backend, whose export format this backend matches.
  - [STORE-004 · MariaDB native vector index storage](STORE-004.md): this backend follows the same generation model and write guarantees, adapted to SQLite files.
  - [SEARCH-001 · Shared semantic search contract](SEARCH-001.md): failure and fallback rules for search.
  - [ADMIN-001 · Settings and index administration](ADMIN-001.md): adapter matrix, Enable action and diagnostics display.
  - [INDEX-001 · Bulk indexing, statistics and post lifecycle](INDEX-001.md): callers of replace, delete, count and clear.
  - [PARSE-001 · Post fragment extraction](PARSE-001.md): fragment metadata.

---

## Summary

`sqlite_buckets` is a vector index backend that keeps each site's index in a local SQLite file, opened through PDO SQLite. It stores every fragment's embedding as float32 bytes and assigns the fragment to random-hyperplane buckets, so [SEARCH-005](SEARCH-005.md) can select candidates through indexed bucket lookups and rank them in PHP. It suits sites whose database has no native vector support. [PDO SQLite](https://www.php.net/manual/en/ref.pdo-sqlite.php) · [SQLite temporary files](https://www.sqlite.org/tempfiles.html)

The administrator chooses where the files live through one wp-config constant. Either a private directory outside every web-served location, or `public`: a folder the plugin creates under uploads and protects against direct downloads.

This spec covers the registry descriptor, the read-only probe, the storage location, provisioning of index generations with their persisted hyperplanes, the shared write, statistics, clear and export operations from [STORE-001](STORE-001.md#shared-contract), and the storage guarantees retrieval relies on.

---

## Goals

- Register `sqlite_buckets` so the adapter matrix lists it with its name, description, setup steps and probe result.
- Let the administrator store index files in a private directory or in a protected, plugin-created folder under uploads, chosen through `JET_AI_SEARCH_SQLITE_DIR`.
- Report through a read-only probe whether this site can host the backend, with an actionable reason when it cannot. The probe never creates a file or directory.
- Provision an empty, isolated target generation with persisted hyperplanes when the switching job asks for one, and report when it is ready.
- Implement every shared index operation with the failure semantics in STORE-001: per-post atomic replacement of fragments together with their bucket memberships, idempotent deletion, distinct counts, clear, and complete export for migration.
- Keep each site's files and each generation separate, including sites that share one directory.
- Report a live generation whose file, schema, metadata, planes or folder protection is missing or incompatible as unusable, never as empty, and never report such a generation as ready for activation.

## Non-goals

- Ranking, candidate probing and result shaping ([SEARCH-005](SEARCH-005.md)).
- Network filesystems (NFS, SMB and similar shared or clustered hosting storage) and any storage without reliable SQLite file locking. Provisioning refuses storage whose locking check fails, but that check cannot detect every unreliable filesystem, so the setup instructions require a local disk.
- Verifying public-folder protection over HTTP. The probe and provisioning make no web requests. Servers that ignore `.htaccess` are covered by the setup instructions only.
- Moving or copying index files. The plugin never moves, copies or renames a generation file. An administrator may move the files as described in [Relocation](#relocation). If the live file is not present under the new storage directory, the live generation is unusable, and the administrator recovers by switching to another backend and back.
- Changing the embedding model, dimension or projection parameters of an existing generation, and migrating a generation between schema versions. A mismatch is reported as unusable, and a new Enable builds a fresh generation.
- The switching job itself: batching, checkpoints, worker ownership, write coordination, recovery rebuild and publishing the active ID belong to [STORE-001](STORE-001.md#switching-adapters). This spec defines only what that job asks of `sqlite_buckets`. An end-to-end switch through Settings → AI Search is verified with that job.
- Deleting old generation files, shrinking files after clear, and uninstall cleanup. Files of failed, abandoned and retired generations stay on disk untouched.
- Encrypting index files.

---

## Admin UI contract

The adapter matrix ([ADMIN-001](ADMIN-001.md)) shows `sqlite_buckets` from its descriptor and probe. No JavaScript change is needed.

- **Name:** “SQLite with PHP vector buckets”.
- **Description:** a local SQLite file with indexed bucket lookups and PHP scoring.
- **Setup instructions,** as ordered text steps that together state:
  1. Enable PDO SQLite in the PHP runtime serving WordPress.
  2. Define `JET_AI_SEARCH_SQLITE_DIR` in wp-config.php, in one of two ways:
     - **Private directory (recommended):** an absolute path to an existing directory outside every web-served location (the server's document root, the WordPress directory, wp-content and uploads). The PHP user that runs WordPress needs write and traverse (execute) permission on it. If PHP's `open_basedir` is set, the directory must be inside one of its entries. Keep the directory and every file in it private, including SQLite journal files and backups.
     - **`public`:** the plugin creates a protected folder with a random name under the uploads directory. The protection relies on `.htaccess`, which Apache and LiteSpeed honor. On Nginx, add this rule to the site's server block, or use a private directory:

       `location ^~ {uploads path}/jet-ai-search- { deny all; }`

       Here `{uploads path}` is the URL path of the site's uploads base URL (`wp_upload_dir( null, false )['baseurl']`), for example `/wp-content/uploads`. The step shows the rule with this site's actual path filled in. The `^~` modifier keeps the site's regular-expression locations (for example static-file rules) from taking precedence. On Caddy, IIS and other servers that ignore `.htaccess`, add an equivalent rule denying web access to that path prefix.
  3. The directory, private or uploads, must be on a local disk. Network filesystems (NFS, SMB and similar shared or clustered hosting storage) may not provide reliable SQLite locking. The plugin refuses storage whose locking check fails, but it cannot detect every unreliable filesystem.
  4. A copy of this site (for example a staging copy of its database) must not share the same private directory with the original, because the copy reuses the original's file names.
  5. To move the index (for example to another server), stop writes to the site first, for example with maintenance mode. Then copy every `jet-ai-search-*` file of the storage directory, including SQLite's `-wal` files, into the new directory and update `JET_AI_SEARCH_SQLITE_DIR`. In public mode, moving the uploads directory moves the index with it.
  6. Reload Settings → AI Search and select Enable. The plugin creates the index file, copies the current index into it, and switches only after the new index is ready.
  7. Results are approximate: bucket lookups can occasionally miss a relevant post.
- **Is supported = No** shows the probe reason from the reason table below.

---

## Data model

### Storage location

`JET_AI_SEARCH_SQLITE_DIR` selects the storage directory for every site of the installation.

| Value | Mode | Storage directory |
| --- | --- | --- |
| Exactly the string `public` | Public | `{uploads basedir}/jet-ai-search-{token}`, where the uploads basedir is the current site's `wp_upload_dir( null, false )['basedir']`. The plugin creates it. |
| An absolute path (`path_is_absolute()`) | Private | The canonical path (`realpath()`) of the configured directory. The plugin never creates, deletes or changes the permissions of this directory. |
| Undefined, not a string, empty, or a relative path | None | The backend is unsupported. |

- **Web-served locations** are the canonical paths of `$_SERVER['DOCUMENT_ROOT']` (ignored when empty or unresolvable, as in WP-CLI and cron), `ABSPATH`, `WP_CONTENT_DIR` and the uploads basedir. A private directory is rejected when its canonical path equals one of them or lies inside one. Symlinks are therefore resolved before the comparison. A private directory that contains a web-served location (for example the parent of the document root) is accepted.
- **Naming the matching location.** When the canonical path lies inside several web-served locations, the diagnostic names the deepest one, the location with the longest canonical path. When several locations have the same canonical path, it names the first of uploads directory, content directory, WordPress directory and document root.
- A protection file is **missing** when no file, link or directory exists at its path. It is **incompatible** when its path holds a symlink, a non-regular file, or a regular file with any other bytes. The plugin writes missing protection files. It never overwrites, deletes or follows an incompatible one; the administrator deletes it so the plugin can recreate it.
- In public mode the folder must be a real directory, not a symlink.

**Public-folder protection** consists of the folder itself, created with mode `0700`, and two regular files the plugin writes into it. Their bytes must match the following blocks exactly, with LF line endings, a final newline, and tabs as indentation.

`.htaccess` denies all web access on Apache 2.4 and 2.2.

```apache
# Jet AI Search: deny all web access to this folder.
<IfModule mod_authz_core.c>
	Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
	Deny from all
</IfModule>
```

`index.php` produces no output and prevents directory listings.

```php
<?php
// Silence is golden.
```

### Relocation

A generation is identified by the site token and its generation number, which are stored in both the site record and the file's metadata, not by its directory. The storage directory is resolved from the current `JET_AI_SEARCH_SQLITE_DIR` value and uploads basedir on each request and is never stored. A generation file found under the current storage directory with the expected name and passing the [usability checks](#usable-generation) is used wherever that directory is, including after the constant changes, after a symlink alias of the same directory is configured, or after a site migration moves the uploads directory. This keeps a large index usable after a move without re-embedding its content. An empty or different directory without the file makes the generation unusable at the **file** part.

### Site record

Each site has one record, the WordPress option `jet_ai_search_sqlite_buckets` (not autoloaded), stored through the WordPress options API:

- `token`: 32 lowercase hexadecimal characters from `random_bytes( 16 )`, generated by the site's first prepare and never changed afterwards. Two sites never share a token, so their file and folder names never collide. A token that does not match `^[0-9a-f]{32}$` is invalid, and no path is ever built from it.
- `generations`: generation number (positive integer) ⇒ state (`provisioning`, `staging`, `live`, `retired` or `failed`).

The probe and strategy read the record and never create it.

### Generations

A generation is one SQLite file holding one self-contained copy of the site's `sqlite_buckets` index. Each site has at most one **live** generation, the one the strategy uses when `sqlite_buckets` is the active backend. A **staging** generation is one a switch is building. Only the **latest recorded** generation can be activated: the highest generation number in the site record, whatever its state. Once a later prepare has recorded a number, even one that then failed, no earlier generation can be activated again. Earlier staging generations and **retired** generations (former live ones) stay on disk and are never used again.

- The file is `jet-ai-search-{token}-g{N}.sqlite` in the storage directory, where N is the generation number. Names are built only from the validated token and the integer N.
- Generation files use SQLite's WAL journal mode, set at prepare and persisted in the file. SQLite creates and removes its own `-wal` and `-shm` companion files next to the database file. The backend creates no other files, except the public-folder protection files.
- A generation file is created with no group or other permission bits (`0600`), regardless of the process umask.
- D comes from the embedding model at provisioning time. The only v1 model is `text-embedding-3-small` (`Data::EMBEDDING_MODEL` and `Data::EMBEDDING_DIMENSION` in `includes/data.php`), so D = 1536.

### File schema

Every generation file holds:

- **Metadata:** schema version (`1` for this spec), embedding model, dimension D, projection format version (`1`), number of plane sets (`4`), planes per set (`12`), the site token and the generation number.
- **Planes:** 4 independent sets of 12 hyperplanes, generated once by prepare and never changed afterwards. Each plane is drawn uniformly at random from the unit sphere in D dimensions, so bucket codes depend only on a vector's direction and every direction is treated alike:
  1. Sample D independent standard-normal coordinates (mean 0, variance 1) in binary64, from a random source that is not seeded with a fixed or predictable value, so two prepares produce different planes.
  2. Divide by the vector's Euclidean length, so it has unit length before float32 rounding. A sample whose length is zero is drawn again.
  3. Store it with its set number (0–3) and plane index (0–11) as a little-endian float32 BLOB of exactly 4 × D bytes.

  Other ways of drawing random unit vectors, for example uniform or ±1 coordinates normalized afterwards, do not meet this rule, because they favor some directions over others and make bucket sizes depend on the corpus's alignment with the coordinate axes. Retrieval ([SEARCH-005](SEARCH-005.md)) reads the planes but never generates them.
- **Fragments:**

  | Field | Type and rule |
  | --- | --- |
  | row key | `INTEGER PRIMARY KEY`, the fragment identity. Unique within a generation. A replacement inserts new rows with new keys. |
  | post ID | Positive integer, required. |
  | ordinal | 0-based position of the fragment in the replacement array, required. (post ID, ordinal) is unique and indexed for replacement and export. |
  | post type | Text of 1 to 64 characters, required (the fragment's `source`). |
  | title, URL, text | `post_title`, `post_url` and `fragment` from [PARSE-001](PARSE-001.md), stored verbatim, required. |
  | embedding | BLOB of exactly 4 × D bytes: the little-endian IEEE 754 float32 encoding of each coordinate, in order. The vector is stored at its original magnitude, never normalized. |

- **Bucket memberships:** one row per (plane set, fragment): plane set number, bucket code (0–4095), the fragment's post type, and the fragment's row key.
  - Unique key on (plane set, bucket code, fragment row key).
  - Index on (plane set, bucket code, post type, fragment row key) for filtered lookup.
  - Index whose leading column is the fragment row key, so removing a post's memberships never scans the membership table.
  - Foreign key to the fragment row key with `ON DELETE CASCADE`. Foreign key enforcement is enabled on every connection the backend opens.

  The bucket code of a fragment in a plane set is computed from the stored float32 vector and that set's persisted planes by this bit rule, which [SEARCH-005](SEARCH-005.md) applies to queries as well: bit i is 1 when the dot product of the stored float32 vector with plane i of that set is greater than or equal to zero (so a zero dot product sets the bit), and plane 0 is the least significant bit. Dot products are binary64 sums over all D coordinates in vector order, computed from the float32-decoded plane and vector values.

Fragment keys other than those above (for example custom keys added through `jet-ai-search/post-fragments`) are not persisted, as in `mysql_scan`.

### Export format

`read_post_batch()` returns the same structure as `mysql_scan` (`includes/vector-index/adapters/mysql-scan/index.php`): `posts` maps post ID to its fragments in ordinal order, and each fragment has `post_id`, `post_title`, `post_url`, `fragment`, `source` and `embedding` (a list of D PHP floats decoded from the stored float32 bytes, without loss). It also returns `next_cursor` (the last post ID in the batch, or the input cursor when the batch is empty) and `done`.

### Usable generation

A generation of this site is usable when all of these hold, checked in this order. Each item names the part a diagnostic reports.

1. **Record:** the site record has a valid token and lists the generation, with state `live` for a live generation, or `staging` or `live` for readiness.
2. **Directory:** the storage directory resolves under the current `JET_AI_SEARCH_SQLITE_DIR` value. In public mode, its `.htaccess` and `index.php` protection files are present and compatible (see [Storage location](#storage-location)).
3. **File:** the generation file exists, is a regular file and not a symlink, and PHP can read and write it.
4. **Database:** the file opens as a SQLite database, its journal mode is WAL, and it has every table and index in [File schema](#file-schema).
5. **Metadata:** the schema version, embedding model, dimension, projection format version, plane counts, token and generation number equal the current values.
6. **Planes:** exactly 48 planes exist, one per (set, index), each a BLOB of 4 × D bytes decoding to finite numbers.

### Compatibility

- There is no legacy `sqlite_buckets` data. Existing `mysql_scan`, `mysql_vector` or `mariadb_vector` rows reach this backend only through the STORE-001 copy, which reuses their embeddings.
- A stored embedding is the single-precision rounding of the written value. Every consumer must accept that precision.

---

## Server-side contract

### Probe

The probe is read-only. It creates, modifies, renames and deletes no file or directory, writes no option, and opens existing generation files read-only. The one exception is the `-wal` and `-shm` companion files that SQLite itself may create when the probe opens an existing live generation in WAL mode. These never change the database's content. It does not create the uploads directory (it reads the uploads basedir with `wp_upload_dir( null, false )`). It runs the applicable checks below in order and stops at the first one that fails. It then reports `supported: false` with that check's reason and runs no later check. It reports `supported: true` only when every applicable check passes.

| # | Mode | Condition | Reason must state |
| --- | --- | --- | --- |
| 1 | Any | PDO SQLite is unavailable (`sqlite` is not among `PDO::getAvailableDrivers()`). | PDO SQLite must be enabled in PHP. |
| 2 | Any | `JET_AI_SEARCH_SQLITE_DIR` is not defined. | Define `JET_AI_SEARCH_SQLITE_DIR` in wp-config.php as an absolute private directory path or `public`. |
| 3 | Any | The value is not a string, is empty, or is a relative path other than `public`. | The value must be an absolute directory path or `public`. |
| 4 | Private | The path does not resolve to an existing directory. | When `open_basedir` is set and the configured path is outside every one of its entries: that PHP's `open_basedir` restriction excludes the directory, and to add the directory to `open_basedir` or use `public`. Otherwise: the configured directory does not exist or cannot be resolved. |
| 5 | Private | The canonical path is, or lies inside, a web-served location. | The directory is web-served, which location it is in (document root, WordPress directory, content directory or uploads directory), and to choose a directory outside them or `public`. |
| 6 | Private | PHP cannot write to or traverse the directory. | PHP needs write and execute (traverse) permission on the directory. |
| 7 | Public | The uploads basedir is unavailable (`wp_upload_dir()` reports an error, or the basedir does not resolve to a directory). | The uploads directory is unavailable. |
| 8 | Public | The site's folder `jet-ai-search-{token}` exists but is a symlink or not a directory, or it holds an incompatible protection file. | The storage folder is not a regular directory; or, for an incompatible protection file, which file (`.htaccess` or `index.php`) is not the plugin's and that deleting it lets the plugin recreate it. |
| 9 | Public | PHP cannot write to or traverse the existing folder or, when it does not exist yet, the uploads basedir. | PHP needs write and execute (traverse) permission on the folder or the uploads directory. |
| 10 | Any | The site record exists and its token is invalid. | The stored index identifier is invalid. |
| 11 | Any | `sqlite_buckets` is active and its live generation is not usable. | Which part is unusable: record, directory (including a missing protection file), file, database, metadata or planes. |

- For row 4, `open_basedir` entries are the non-empty parts of `ini_get( 'open_basedir' )` split on `PATH_SEPARATOR`. The configured path is outside an entry when it neither equals that entry nor starts with it as a path prefix. The comparison uses the configured path as written, because PHP refuses to resolve paths outside `open_basedir`.
- Checks 8 and 9 use the token from a valid site record. With no record or an invalid token, check 8 passes and check 9 tests the uploads basedir.
- Check 9 runs before check 10, so in public mode a site record with an invalid token is reported at check 10 only when the uploads basedir is usable.
- When `sqlite_buckets` is not active, a site with no generation is supported once checks 1–10 pass. A missing generation file is provisionable when its directory is usable. Existing generations and files do not affect support then, because Enable always prepares a new one.

### Target lifecycle

This backend implements the [target lifecycle in STORE-001](STORE-001.md#target-lifecycle) as follows.

- **Prepare target.**
  1. Validate the storage location as in probe checks 1–10.
  2. In public mode, create the site's folder with mode `0700` if it does not exist, and write any missing protection file. An incompatible protection file stops prepare (step 1 already rejects it through probe check 8) and is left untouched.
  3. If the site has no record, create one with a new token.
  4. Record a new generation number in state `provisioning`. The number is above every generation recorded for the site, and no file with its name exists in the storage directory.
  5. Create the generation file without opening or overwriting any existing file, with mode `0600`.
  6. Set WAL journal mode, then, in one transaction, create the schema and write the metadata and newly generated planes.
  7. Verify that the file supports SQLite locking: while one connection holds a write transaction on it, a second connection is refused a write lock.
  8. Save state `staging` and return the generation number.

  Prepare never touches the live generation, other generations, other sites' records or files, the active backend ID or the source backend's data. Failures are handled by when they happen:
  1. **Before a generation number is recorded** (an invalid location, an incompatible protection file, a folder or protection file that cannot be created, or a site record that cannot be saved): return a `WP_Error` without a generation number in its data. No generation record and no generation file exist for the attempt. Because no number was used, a later successful prepare yields an empty, `ready` generation, with no constraint on its number.
  2. **After the `provisioning` record exists** (file creation, schema, metadata or plane writes, setting WAL mode, the locking check, or saving `staging` fails): return a `WP_Error` whose data has the generation number, then try to set the record to `failed`. If saving `failed` also fails, the error is still returned and the record stays `provisioning`. A file that was already created stays in place, unused.
  3. A generation in `provisioning` or `failed` is never ready and can never be activated. A later prepare always takes a number above every recorded one, so it yields a new, empty generation whatever an earlier attempt left behind.
- **Target index.** The shared index operations below, bound to the staging generation. The switching job copies and applies coordinated writes through it. SEARCH-005 retrieval on it searches the staging generation.
- **Readiness status.** Memberships are written with each fragment, so readiness needs no build step. A prepared generation is `ready` when it is [usable](#usable-generation) with state `staging` or `live`. Otherwise it is `failed`, with a safe reason naming the first unusable part. For example, a plugin update that changes the embedding model while a switch is pending makes its target `failed`, and a new Enable prepares a fresh generation. Readiness never fails because time has passed, and it never returns `pending`.
- **Activate target.** Refused with a `WP_Error`, leaving every generation's state unchanged, unless the target is the latest recorded generation (see [Generations](#generations)), its state is `staging` and its readiness is `ready`. On success, one save of the site record makes the staging generation `live` and the previous live generation, if any, `retired`. Its file is left in place. If that save fails, activation returns a `WP_Error` and no state changes. From then on, a strategy resolved for `sqlite_buckets` uses the new live generation. Activation does not change the active backend ID; STORE-001 publishes that.

### Strategy resolution

`create_index()` binds the site's live generation. It never provisions a generation, never creates a generation file, and opens the file without SQLite's create flag, so a missing file stays missing. In public mode, it writes a missing `.htaccess` or `index.php` into the existing folder before binding. It never overwrites an incompatible one, and it does not create a missing folder. When `sqlite_buckets` is active and its live generation is not usable, every shared operation returns a `WP_Error`. That includes a protection file that is incompatible or could not be written. None returns an empty result in that case, and none creates a file.

### Connections and locking

- The backend uses its own PDO SQLite connection per generation file and request. It never runs index statements through `$wpdb`, so a transaction open on the WordPress database is neither committed nor joined by index operations.
- Each connection enables foreign key enforcement and sets a busy timeout of 5 seconds.
- In WAL mode, a reader (export, counts, search) works from its own snapshot and neither blocks a writer nor waits for one. Search and export therefore keep running during bulk indexing and switch copies of large indexes.
- A write that cannot obtain the lock within the busy timeout fails as a lock timeout.
- Writes take the write lock when their transaction starts, keep transactions to a single operation, and commit or roll back before returning.

### Shared index operations

All operations act on exactly one generation file of the current site and bind every value as a parameter.

- **`replace_post_fragments(post_id, fragments)`.**
  1. Validate the whole set before opening a write transaction. The post ID must be a positive integer. Every fragment must have:
     - an embedding of exactly D integers or floats, each finite and within single-precision range (no NaN, ±Infinity or magnitude above about 3.4028235e38);
     - a post type of 1 to 64 characters;
     - string title, URL and text.
  2. A failed validation returns a `WP_Error` and writes nothing.
  3. In one transaction, delete the post's fragments (and with them their memberships), then insert the complete set with ordinals 0…n−1 and exactly four memberships per fragment, one per plane set.
  4. Concurrent replacements of the same post are serialized by SQLite's single writer lock, so the result is exactly one of the submitted sets. Both calls succeed when the lock is obtained within the busy timeout.
  5. Any storage failure, including a lock timeout or a full disk, rolls back. It preserves the previous fragments together with their memberships and returns a `WP_Error`.
  6. An empty set behaves as `delete_post`.
- **`delete_post(post_id)`.** Removes that post's fragments and their memberships only. Returns `true` if the post was absent.
- **`count_indexed_posts_by_type()`.** Returns `post_type => number of distinct post IDs`. An empty generation returns `[]`. A failure returns a `WP_Error`, never `[]` or zeros.
- **`clear()`.** Removes every fragment and membership of this generation in one transaction. The schema, metadata and planes remain, and the generation stays usable and ready without a new prepare. A failure returns a `WP_Error` and leaves the generation unchanged.
- **`read_post_batch(after_post_id, limit)`.**
  - Select up to `limit` distinct post IDs greater than the cursor, in ascending order (keyset paging).
  - Return each selected post's complete fragments in ordinal order with decoded embeddings. Read the batch inside one read transaction, so a replacement committed during the read is seen whole or not at all.
  - `done` is true when no post ID greater than the batch's last post ID exists.
  - A row whose embedding BLOB is not exactly 4 × D bytes or decodes to a non-finite number, or whose required fields are NULL, makes the whole batch return a `WP_Error` that names the post ID. No partial batch is returned.
- **`search(embedding, options)`.** Retrieval on a usable live or staging generation is specified in [SEARCH-005](SEARCH-005.md). On an unusable generation, `search()` returns the unusable-generation error like every other operation. Until SEARCH-005 is implemented, `search()` on a usable generation returns a `WP_Error` saying that semantic search is not yet available for this backend, and runs no SQLite statement.

### Errors

Failures are `WP_Error` objects whose code identifies the operation's failure class. Lock timeouts and full-disk failures each have their own code, distinct from each other and from other storage failures. The message is safe to display. It contains no absolute path, no generation file or storage folder name (both contain the token), no token, no SQL text and no raw SQLite error. It may name the fixed, publicly known names `.htaccess`, `index.php`, `wp-config.php` and `JET_AI_SEARCH_SQLITE_DIR`, which disclose nothing about this site. The error data is an array with these keys:

- `backend`: always `sqlite_buckets`.
- `generation`: the generation number, present only once a number has been recorded for the failing operation.
- `detail`: a non-empty description of the underlying failure (for example the failed filesystem call, the option save, the invalid metadata field, or the SQLite message). It is always present.
- `sqlite_error`: present only when SQLite reported the failure, holding SQLite's error code and message.

These diagnostics go in the error data only. Admin surfaces follow [ADMIN-001](ADMIN-001.md) and show only the message.

---

## Extensibility

- The descriptor is registered by the plugin in `Registry::register_default_adapters()` (`includes/vector-index/registry.php`) under the allowed ID `sqlite_buckets`, and implements `Vector_Index\Target_Lifecycle` (`includes/vector-index/target-lifecycle.php`). Third-party code cannot replace it (STORE-001 rejects duplicates).
- `JET_AI_SEARCH_SQLITE_DIR` is the only configuration point. There is no filter for the storage path.
- Existing hooks keep their behavior: `jet-ai-search/post-fragments` supplies fragments, `jet-ai-search/index-failed` receives auto-fetch failures (`includes/auto-fetch.php`), and `jet-ai-search/search-failed` receives search failures. This backend adds no hooks.

---

## Performance considerations

- Replacement runs once per indexed post on manual fetch and auto-fetch. It touches only that post's fragments and their memberships, found through the (post ID, ordinal) index and the membership index led by the fragment row key.
- All writers of a site's generation share one SQLite write lock. A save request blocked by another writer waits at most 5 seconds before reporting a lock timeout.
- Export reads at most `limit` posts per call. It never loads the whole generation.
- A stored embedding takes 6,144 bytes at D = 1536, plus four membership rows. Clear does not shrink the file.
- WAL mode lets search and export read concurrently with the single writer. The `-wal` file can grow temporarily during large transactions such as clear, and SQLite's automatic checkpoints fold it back into the database.
- Protection checks in public mode read two small files per strategy resolution. Relocation needs no stored path and no rebuild, so moving a large index costs only the file copy.
- Resolving the strategy reads the site record, checks the directory, file, schema and metadata with a bounded number of statements, and scans no fragment rows.

---

## Security considerations

- **Trust boundary of the files.** A generation file contains all indexed content, which can include drafts and password-protected posts sent through auto-fetch ([INDEX-001](INDEX-001.md)). Private mode keeps it outside every web-served location. Public mode relies on the unguessable 128-bit folder and file names, the `.htaccess` deny rule, the empty `index.php`, mode `0700` on the folder and `0600` on files. Owner-only modes block direct reads only where the web server runs as a different user from PHP. On servers that ignore `.htaccess`, the administrator must add a deny rule, as the setup instructions state.
- **Paths.** Paths are built only from the canonical storage directory, the fixed `jet-ai-search-` prefix, the validated token and an integer generation number. A token from the site record that is not 32 lowercase hexadecimal characters is never used. The backend never follows a symlinked generation file, and in public mode it never uses a symlinked folder.
- **Values.** Post IDs, text, embeddings and limits are always bound. SQL identifiers are fixed by the schema.
- **Capabilities.** Capability and nonce checks for Enable are owned by [ADMIN-001](ADMIN-001.md) and STORE-001. This backend creates files and folders only when the switching job calls prepare, and when strategy resolution restores public-folder protection files. It never deletes a file or folder.
- **Disclosure.** Probe reasons and error messages never include absolute paths, generation file or storage folder names, the token, SQL or raw SQLite errors. They may name only the fixed names `.htaccess`, `index.php`, `wp-config.php` and `JET_AI_SEARCH_SQLITE_DIR`.

---

## Observability / debugging

- Probe reasons name the failing requirement, including which part of an unusable live generation is missing or incompatible, and which kind of web-served location a rejected private directory is in.
- Storage errors carry the backend ID, the generation number when recorded, the failure detail and, when SQLite reported it, the SQLite error in `WP_Error` data, for logging through the existing failure actions. Lock timeouts and full-disk failures are identifiable by their error codes.

---

## Acceptance criteria

Fixture notes: “a private directory” means a fresh temporary directory outside the test WordPress checkout, writable by the PHP user, assigned to `JET_AI_SEARCH_SQLITE_DIR`. “Public mode” means `JET_AI_SEARCH_SQLITE_DIR` is `public` and the test install's uploads basedir is writable. Vectors are D = 1536 unless stated. “Float32 equal” means equal to the value after a PHP `pack('g')`/`unpack('g')` round trip. “Holds set S” means `read_post_batch(post_id − 1, 1)` returns exactly S's fragments in submitted order, with equal metadata and float32-equal embeddings, and each fragment has exactly four memberships, one per plane set, with the codes AC-14 defines.

- [ ] **AC-01 Registered descriptor:** Given the plugin is loaded, when the registry's admin snapshot is built, then it contains one implemented `sqlite_buckets` row named “SQLite with PHP vector buckets” with a non-empty description and setup steps that state PDO SQLite, both forms of `JET_AI_SEARCH_SQLITE_DIR` (an absolute private path outside the document root, WordPress directory, wp-content and uploads, or `public`), write and traverse permission, the `open_basedir` requirement, that public mode relies on `.htaccess`, the Nginx rule, that Caddy, IIS and other servers that ignore `.htaccess` need an equivalent rule, that storage must be on a local disk rather than a network filesystem, that a site copy must not share the private directory, how to move the index (stop writes, copy every `jet-ai-search-*` file including `-wal` files, update the constant), and that results are approximate. With the default uploads location, the steps contain exactly `location ^~ /wp-content/uploads/jet-ai-search- { deny all; }`. Given the uploads base URL is `https://example.test/media` (set through the `upload_dir` filter), they contain exactly `location ^~ /media/jet-ai-search- { deny all; }`. Building the snapshot creates no uploads directory.
- [ ] **AC-02 Read-only probe of a fresh private directory:** Given PDO SQLite, an empty private directory, no site record and `mysql_scan` active, when the probe runs, then it returns `supported: true` with an empty reason. The directory listing (including hidden files) and all plugin options are unchanged.
- [ ] **AC-03 Read-only probe in public mode:** Given public mode, no site record, no `jet-ai-search-*` folder and no uploads folder for the current month, when the probe runs, then it returns `supported: true`. No file or directory is created under the uploads basedir, and all plugin options are unchanged.
- [ ] **AC-04 Unsupported environments give a reason:** For each condition N from 1 to 10 in the probe reason table, given an environment where the applicable checks before N pass and check N fails, when the probe runs, then it returns `supported: false` with a reason containing row N's required content, and changes nothing, as in AC-02. The environments are, by row:
  1. PDO SQLite reported unavailable;
  2. the constant undefined;
  3. one run each with the value `''`, `123` and `relative/dir`;
  4. a nonexistent absolute path, and separately a path to a regular file;
  5. see AC-05;
  6. a directory without write permission, and separately one without execute permission;
  7. `wp_upload_dir()` reporting an error;
  8. a site record whose token's folder is a symlink to a directory, and separately a regular file at that path;
  9. an unwritable uploads basedir with no folder;
  10. a site record whose token is `../escape`, in private mode.

  Given checks 2 and 4 would both fail (scripted), the reason is row 2's.
- [ ] **AC-05 Web-served locations are rejected by canonical path:** Given private mode with the configured directory set (one case per run) to `ABSPATH`, a subdirectory of `ABSPATH`, a subdirectory of `WP_CONTENT_DIR`, a subdirectory of the uploads basedir, a subdirectory of a non-empty `$_SERVER['DOCUMENT_ROOT']`, and a directory outside them reached through a symlink placed outside them that resolves inside `ABSPATH`, when the probe runs, then it returns `supported: false` with row 5's reason naming the matching location. Given a directory outside all of them reached through a symlink that resolves outside them, and given the parent directory of `ABSPATH`, with `$_SERVER['DOCUMENT_ROOT']` empty, the probe passes row 5. Precedence (each case with the document root set to `ABSPATH`, the default nesting `ABSPATH` ⊃ `WP_CONTENT_DIR` ⊃ uploads):
  - a subdirectory of uploads names the uploads directory;
  - a subdirectory of `WP_CONTENT_DIR` outside uploads names the content directory;
  - a subdirectory of `ABSPATH` outside wp-content names the WordPress directory;
  - `ABSPATH` itself (equal to the document root) names the WordPress directory;
  - with the document root set to a directory inside uploads, a subdirectory of it names the document root, the deepest match;
  - with `WP_CONTENT_DIR` and the uploads basedir resolving to the same canonical directory (through a symlink), that directory names the uploads directory.
- [ ] **AC-06 Unusable live generation is reported, not hidden:** Given `sqlite_buckets` active with a populated live generation in private mode, when one of these happens (one case per run), then the probe returns `supported: false` with a reason naming the listed part:
  - the site record no longer lists the generation as `live` (record);
  - `JET_AI_SEARCH_SQLITE_DIR` points to another empty private directory (file);
  - `JET_AI_SEARCH_SQLITE_DIR` points to another private directory holding only a copy of a different generation's file (file);
  - the file is deleted (file);
  - the file is replaced by a symlink to a copy of itself (file);
  - the file is made unreadable (file);
  - the file is overwritten with non-SQLite bytes (database);
  - the file's journal mode is changed to `DELETE` (database);
  - the membership table is dropped (database);
  - the metadata gives schema version 2, another model, dimension 1024 or projection format version 2 (metadata);
  - the metadata gives another token or generation number (metadata);
  - one plane row is deleted (planes);
  - one plane BLOB is truncated to 100 bytes (planes).

  In each case, after a new request resolves the strategy, `count_indexed_posts_by_type()`, `read_post_batch(0, 10)`, `replace_post_fragments()`, `delete_post()`, `clear()` and `search()` each return a `WP_Error`, and no generation file is created (in particular, the deleted file stays absent).
- [ ] **AC-07 Prepare an empty target generation:** Given a private directory with `mysql_scan` active and indexed, when prepare runs, then:
  - it returns a generation number N;
  - the site record has a 32-character lowercase hexadecimal token and lists N as `staging`;
  - `jet-ai-search-{token}-g{N}.sqlite` exists with no group or other permission bits, also when the process umask is `0000`;
  - the file's metadata holds schema version 1, model `text-embedding-3-small`, dimension 1536, projection format version 1, 4 plane sets, 12 planes per set, the token and N;
  - it has 48 planes, each 6,144 bytes, whose float32 decoding has Euclidean length within 1e-5 of 1;
  - the 73,728 plane coordinates pooled across the 48 planes, each multiplied by √D, have a mean within ±0.05 of 0, a standard deviation between 0.95 and 1.05, and an excess kurtosis within ±0.2 of 0 (normalized uniform coordinates give about −1.2, normalized ±1 coordinates −2);
  - it holds no fragments or memberships;
  - `PRAGMA journal_mode` on a new connection returns `wal`;
  - `PRAGMA index_list` and `PRAGMA foreign_key_list` show the unique (post ID, ordinal) key, the membership unique key, the filtered-lookup index, an index led by the fragment row key, and a cascading foreign key from memberships to fragments;
  - the active backend ID and the `mysql_scan` rows are unchanged.

  A second prepare yields a different number whose planes differ from the first file's.
- [ ] **AC-08 Public mode creates a protected directory:** Given public mode and no `jet-ai-search-*` folder, when prepare runs, then the folder `{uploads basedir}/jet-ai-search-{token}` exists with mode `0700`. It contains `.htaccess` and `index.php` as regular files whose bytes equal the contents specified in [Storage location](#storage-location), `index.php` produces no output when included, and the folder also holds the generation file. Its `-wal` and `-shm` companion files are not required to exist when the test inspects the folder, because SQLite removes them when the last connection closes; any that do exist are in this folder next to the generation file, with the generation file's name plus `-wal` or `-shm`. Nothing else is created in the folder or elsewhere under the uploads basedir. Given the folder path is a symlink to a writable directory, prepare returns a `WP_Error` and writes nothing through the symlink. Given the folder exists with an `.htaccess` holding other bytes, and separately with `index.php` as a symlink to a file outside it (one case per run), prepare returns a `WP_Error` with no generation number, records no generation, and leaves the existing file or symlink and its target byte for byte unchanged.
- [ ] **AC-09 Readiness status:** Given a just-prepared generation, readiness returns `ready`, also after 1,000 fragments are written to it. It returns `failed` with a safe reason naming the part in each of these cases (one per run): the generation's state is `provisioning` or `failed`; the record no longer lists it; each AC-06 file, database, metadata and planes case applied to the staging file; and, in public mode, a deleted `.htaccess`, an `.htaccess` with one byte appended, and an `index.php` replaced by a symlink to an identical file (directory). Readiness does not write protection files. Repeated checks never change `ready` or `failed` to another state by time alone, and readiness never returns `pending`.
- [ ] **AC-10 Failed provisioning keeps the current selection:** Given `mysql_scan` active with indexed posts, each of these simulated failures during prepare returns a `WP_Error` whose data has `backend` `sqlite_buckets` and a non-empty `detail`, and leaves the active backend ID and every `mysql_scan` row unchanged.

  Failures before a generation number is recorded have no `generation` key in their data. After each, no generation record or file exists for the attempt, and a following successful prepare (with the cause removed) yields an empty, `ready` generation:
  - the private directory lies inside `ABSPATH`, and no site record is created either;
  - saving the site record with the `provisioning` generation fails, and `sqlite_error` is absent because SQLite was not involved.

  Failures after the generation number N is recorded have `generation` N in their data, and a following successful prepare yields a number greater than N:
  - creating the generation file fails: its state is `failed`, `sqlite_error` is absent, and activating it is refused;
  - writing the planes fails with a SQLite error: its state is `failed`, `sqlite_error` holds SQLite's code and message, the file stays in place, and activating it is refused;
  - the locking check reports that a second connection obtained a write lock: its state is `failed`, and activating it is refused;
  - file creation fails and saving `failed` also fails: its state stays `provisioning`, its readiness is `failed`, and activating it is refused;
  - saving `staging` fails: its state is not `staging`, and activating it is refused.

  Given a file with the next generation's name already exists in the storage directory (placed by the fixture), prepare leaves that file byte-for-byte unchanged and returns a generation whose file is a different, new file.
- [ ] **AC-11 Activation:** Given a target that is not the latest recorded generation (including a `ready` staging generation N after a later prepare recorded N+1 and then failed before reaching `staging`, so that N+1 is `failed` or `provisioning`), is in `provisioning` or `failed` state, or whose readiness is `failed` for any AC-09 reason, activate returns a `WP_Error` and every generation's state is unchanged. Given saving the site record fails during activation, it returns a `WP_Error` and no state changes. Given the latest recorded generation is `staging` and `ready` and the site already has a live generation, activate makes the staging generation `live` and the previous one `retired`, with its file unchanged byte for byte. A strategy resolved for `sqlite_buckets` afterwards reads and writes only the new live generation.
- [ ] **AC-12 Protection files are restored when missing and never overwritten:** Given `sqlite_buckets` active in public mode with a populated live generation:
  - when `.htaccess` (and, in a second run, `index.php`) is deleted, the probe returns `supported: false` with row 11's reason naming the directory and writes nothing; after a new request resolves the strategy, the file is rewritten with its specified bytes and counts return the indexed posts;
  - when `.htaccess` is deleted and the folder is made unwritable before resolution, every shared operation returns a `WP_Error`, `.htaccess` stays absent, and the probe returns `supported: false` with row 9's reason;
  - when `.htaccess` holds other bytes, or `index.php` is replaced by a symlink to a file outside the folder (one case per run), then after a new request resolves the strategy every shared operation returns a `WP_Error`. The probe returns `supported: false` with row 8's reason naming the file and saying that deleting it lets the plugin recreate it. The file or symlink and the symlink's target stay byte for byte unchanged. After the fixture deletes the file, the next resolution rewrites it and operations succeed.
- [ ] **AC-13 Repeated replacement:** Given a live generation where post 10 holds a 3-fragment set, when post 10 is replaced with set B (2 fragments) and then with set C (4 fragments), then post 10 holds C. The membership table holds exactly 16 rows for post 10's fragments and none for its earlier row keys.
- [ ] **AC-14 Bucket memberships follow the persisted planes:** Given a generation file whose planes the fixture overwrote with known values before any write (for example axis-aligned unit vectors), when fragments with chosen vectors are replaced, then each fragment's membership in set s has the bucket code whose bit i is 1 exactly when the dot product of the stored float32 vector with plane i of set s is nonnegative, with plane 0 as the least significant bit. The cases include a vector with a zero dot product (bit set) and two vectors with the same direction and different magnitudes (equal codes). The stored embedding of each is float32 equal to the input, at its original magnitude.
- [ ] **AC-15 Concurrent replacement of one post:** Given post 10 is absent, when two PHP processes replace post 10 at the same time with sets B (2 fragments) and C (4 fragments), then both calls return `true`, and post 10 afterwards holds exactly B or exactly C, with no mixture, duplicate ordinals or orphaned memberships. Repeating the race 20 times never produces another outcome.
- [ ] **AC-16 Validation before commit:** Given post 10 holds set A and post 11 holds set X, when post 10 is replaced with a set in which one fragment has (one case per run) 1535 or 1537 numbers, NaN, INF, 1e39, a non-numeric value, no embedding, an empty or 65-character post type, or a non-string title, then each call returns a `WP_Error`, and posts 10 and 11 still hold A and X. A post ID of 0 or −1 also returns a `WP_Error` and changes nothing.
- [ ] **AC-17 Failed replacement keeps fragments and memberships together:** Given post 10 holds set A, when replacing it with a 3-fragment set and the database rejects the second fragment's insert, and separately when it rejects the third fragment's second membership insert, then each call returns a `WP_Error`, and post 10 still holds exactly A with its original row keys and membership rows.
- [ ] **AC-18 Lock timeout and full disk:** Given post 10 holds set A and a second process holds a write transaction on the live file:
  - if the lock is released 1 second after the call starts, `replace_post_fragments(10, B)` returns `true` and post 10 holds B;
  - if the lock is held for 10 seconds, the call returns a `WP_Error` with the lock-timeout code no sooner than 4.5 and no later than 7 seconds after it starts, and post 10 still holds A.

  Given the connection's database cannot grow (for example the file has reached its maximum page count) and post 10 holds A, replacing post 10 with a large set returns a `WP_Error` with the full-disk code, distinct from the lock-timeout code, and post 10 still holds A.
- [ ] **AC-19 Empty replacement and repeated deletion:** Given posts 10 and 11 are indexed, when post 10 is replaced with an empty set, then post 10 is absent with no memberships, and post 11 is unchanged. Calling `delete_post(10)` twice more returns `true` both times.
- [ ] **AC-20 Distinct counts by type:** Given posts 10 (type `post`, 3 fragments), 11 (`post`, 1) and 12 (`page`, 2), `count_indexed_posts_by_type()` returns `['post' => 2, 'page' => 1]`. An empty live generation returns `[]`. A count query that fails returns a `WP_Error`.
- [ ] **AC-21 Clear:** Given a live generation with fragments, when `clear()` runs, then it returns `true`, there are no fragments or memberships, counts return `[]`, the metadata and 48 planes are unchanged, readiness returns `ready` without a new prepare, and a new replacement succeeds and is exported. Given a generation of 100,000 fragments, clear also returns `true` and leaves no fragments or memberships. Given a failing clear statement, it returns a `WP_Error` and every fragment and membership remains.
- [ ] **AC-22 Export across page boundaries:** Given posts 3, 5, 8, 13 and 21 with 1–3 fragments each:
  - `read_post_batch(0, 2)` returns posts 3 and 5 with `done: false` and `next_cursor: 5`;
  - `read_post_batch(5, 2)` returns 8 and 13 with `done: false`;
  - `read_post_batch(13, 2)` returns 21 with `done: true`.

  Every fragment's metadata matches what was written, in ordinal order. Its embedding is float32 equal to what was written, including coordinates such as `0.1`, `1/3` and `1.0000001` that need nine significant digits, and a vector of norm 37.5. An empty generation and a cursor of 21 each return no posts with `done: true`.
- [ ] **AC-23 Corrupt rows fail the batch:** Given a generation where one row of post 8 has (written directly in the fixture, one case per run) a NULL title, text or post type, an embedding of 6,140 bytes, or an embedding containing a float32 NaN, when a batch including post 8 is read, then it returns a `WP_Error` naming post 8 and no posts.
- [ ] **AC-24 Consistent export of one post:** Given post 10 holds set A (2 fragments) and posts 1–9 and 11–20 are indexed, a writer process alternately replaces post 10 with sets B (3 fragments) and A in a loop of short transactions, holding no lock deliberately. A reader process then calls `read_post_batch(9, 1)` until 20 calls have returned, starting only after the writer has committed its first replacement. The writer commits at least 20 replacements between the reader's first and last call. Then every one of the 20 calls returns a batch (no `WP_Error`) holding post 10 with exactly A or exactly B, in ordinal order, with no mixture. Any read error fails the criterion.
- [ ] **AC-25 Site and generation isolation:** Given sites A and B share one private directory, each with a live generation holding post 10, and site A also has a staging generation holding post 10, when site A's live strategy replaces, deletes, counts, exports and clears, then only site A's live file changes or is reported. Site B's file and site A's staging file are unchanged byte for byte. Sites A and B have different tokens and file names.
- [ ] **AC-26 Bound values and trusted identifiers:** Given a fragment whose title, URL and text contain `'`, `"`, `\`, `;`, `--`, a NUL byte and non-ASCII text, and a post type containing `'`, when it is replaced and exported, then the values round-trip byte for byte. Given a site record whose token is `../escape` or 31 hex characters, prepare returns a `WP_Error`. The probe reports row 10, every shared operation of an active backend returns a `WP_Error`, and no file outside the storage directory is opened or created.
- [ ] **AC-27 Safe diagnostics:** Given any failure in AC-04, AC-05, AC-06, AC-09, AC-10, AC-11, AC-12, AC-16, AC-17, AC-18, AC-20, AC-21 or AC-23, the returned reason or `WP_Error` message contains no absolute path, no `jet-ai-search-` generation file or folder name, no token, no SQL statement and no raw SQLite error text. The only file or configuration names it may contain are `.htaccess`, `index.php`, `wp-config.php` and `JET_AI_SEARCH_SQLITE_DIR`; AC-12's row 8 reason names `.htaccess` or `index.php` under this allowance. Every `WP_Error` among them has data with `backend` `sqlite_buckets` and a non-empty `detail`. `generation` is present exactly when a generation number had been recorded for the failing operation (AC-10 lists the cases without it). `sqlite_error` is present exactly when SQLite reported the failure: present for the AC-17 insert rejections, the AC-18 lock timeout and full disk, and the AC-10 plane write; absent for validation failures (AC-16) and the AC-10 option-save and file-creation failures.
- [ ] **AC-28 Old generations are kept:** Given site A has a staging generation left by a failed switch (with fragments) and a retired generation from an earlier period when `sqlite_buckets` was active, while `mysql_scan` is active, when prepare runs again, then both earlier files are unchanged byte for byte and their states are unchanged, and the new staging generation is a different, empty file.
- [ ] **AC-29 Copy from the stock index:** Given a site on `mysql_scan` with indexed posts of two types, when every batch from its `read_post_batch()` is written through a prepared `sqlite_buckets` target's `replace_post_fragments()` and the target is activated, then the target's counts equal the source counts, its export returns every source post with equal metadata and float32-equal embeddings, and every fragment has four memberships.
- [ ] **AC-30 Search before SEARCH-005:** Given `sqlite_buckets` active with a usable, populated live generation and SEARCH-005 not implemented, a direct `search()` with a valid embedding returns a `WP_Error`, not `[]`, and runs no SQLite statement. Its message says semantic search is not yet available for this backend, and its data has the backend ID and generation number. An AI-eligible WordPress search with a visible keyword match returns the keyword results, fires `jet-ai-search/search-failed` once with that error and exposes it through `get_last_error()`.
- [ ] **AC-31 WordPress database transactions are untouched:** Given a live generation where post 10 holds set A and post 11 is indexed, and the WordPress connection has started a transaction and inserted a row into a scratch table, when the already resolved strategy runs `replace_post_fragments(10, B)`, `delete_post(11)`, `count_indexed_posts_by_type()`, `read_post_batch(0, 10)` and `clear()`, then each succeeds and issues no query through `$wpdb`. After the caller rolls back, the scratch row is absent.
- [ ] **AC-32 Direct web access is denied on Apache:** Given a disposable WordPress site served by Apache 2.4 with `AllowOverride All` for uploads and the HTTP fixture below, when an anonymous HTTP client requests the generation file's URL and the folder's URL, then both responses have status 403 and no file content.
- [ ] **AC-33 `open_basedir` is named in the reason:** Given private mode with `open_basedir` set to the test WordPress checkout and the system temporary directory, when `JET_AI_SEARCH_SQLITE_DIR` is an existing directory outside both entries, then the probe returns `supported: false` with row 4's `open_basedir` reason, which suggests adding the directory to `open_basedir` or using `public`. When it is a nonexistent path inside the temporary directory entry, the reason is row 4's “does not exist or cannot be resolved” text and does not mention `open_basedir`. With `open_basedir` unset, a nonexistent path also gives the “does not exist” text. No reason contains the configured path.
- [ ] **AC-34 The documented Nginx rule denies direct web access:** Given a disposable WordPress site served by Nginx with the site's regular static-file locations, the HTTP fixture below, and the rule from the setup steps added to the server block, when an anonymous HTTP client requests the generation file's URL, the folder's URL, and the URLs of its `.htaccess` and `index.php`, then every response has status 403 and no file content. Without the rule, the generation file's URL is served, confirming that the rule is what protects it.
- [ ] **AC-35 A relocated generation stays usable:** Given `sqlite_buckets` active in private mode with a populated live generation in directory P1, and no writes in progress:
  - when the fixture copies every `jet-ai-search-*` file of P1 into a new private directory P2 and sets `JET_AI_SEARCH_SQLITE_DIR` to P2, then the probe returns `supported: true`. After a new request resolves the strategy, counts and export equal those before the move, a replacement of post 10 succeeds, and P1's files stay byte for byte unchanged;
  - when `JET_AI_SEARCH_SQLITE_DIR` is set to a symlink that resolves to P1, the probe returns `supported: true` and operations act on P1's file;
  - given public mode with the same setup, when the fixture copies the uploads basedir to a new location and an `upload_dir` filter returns it, then the probe returns `supported: true` and counts equal those before the move.

  The site record is unchanged in every case.

HTTP fixture for AC-32 and AC-34: set `JET_AI_SEARCH_SQLITE_DIR` to `public`. Through the adapter lifecycle, prepare a generation, write fragments for at least two posts through its target index, and activate it. Then set `sqlite_buckets` as the active backend directly in the fixture. The end-to-end Settings → AI Search switch is verified with the STORE-001 switching job, not here.

---

## Test plan

Test levels:

- **PHP unit:** plugin code against real SQLite files in a temporary directory, with scripted WordPress functions, constants and options. No database server.
- **WordPress integration:** the WordPress test install on the disposable MySQL 9 server (13309, see [tests/README.md](../tests/README.md)) for options, uploads and `pre_get_posts`, with the index in a temporary private directory outside the test checkout or in the install's uploads basedir. A controlled embedding response is used where search runs.
- **Manual QA:** disposable WordPress sites served by Apache (AC-32) and by Nginx (AC-34), for example a new LocalWP site. Checks on an existing local or staging installation need the owner's authorization first.

| Criteria | Level | Entry point | Fixtures and notes |
| --- | --- | --- | --- |
| AC-01 | PHP unit | Registry admin snapshot | Default registry, once with the default uploads base URL and once with an `upload_dir` filter returning `https://example.test/media`. |
| AC-33 | PHP unit in separate PHP processes | Probe | `open_basedir` can only be tightened within a process, so each case runs in its own process with `open_basedir` set before the probe. |
| AC-02, AC-03 | WordPress integration | Probe | Snapshot the directory tree (including hidden files and modes) and plugin options before and after. |
| AC-04 | PHP unit, WordPress integration | Probe | Unit with scripted driver list, constant values, `wp_upload_dir()` results and the two-failure case. Integration for rows 4, 6, 8, 9 and 10 with real directories, permissions and symlinks. Skip the permission rows when running as root. |
| AC-05 | WordPress integration | Probe | Real directories and symlinks under and outside the test checkout. Set `$_SERVER['DOCUMENT_ROOT']` per case. For the equal-path precedence case, point the uploads basedir at `WP_CONTENT_DIR` through a symlink and the `upload_dir` filter. |
| AC-06, AC-09, AC-12 | WordPress integration | Probe, readiness, strategy resolution, shared operations | Populated generation, then edit the site record, constant, file, journal mode, schema, metadata or planes directly, or delete, alter or symlink protection files. Resolve a fresh strategy after each change. Compare protection files and symlink targets by hash. |
| AC-07, AC-08, AC-11, AC-28 | WordPress integration | Prepare, readiness, activate | Inspect the site record, file modes (run once with umask `0000`), `PRAGMA` output, metadata and planes. AC-08 runs in public mode. Compute the AC-07 plane statistics from the float32-decoded planes of one prepared file. Check AC-08's folder contents after prepare returns, accepting `-wal` and `-shm` files only next to the generation file. For AC-11, record N+1 through a prepare whose file creation is made to fail. |
| AC-10 | PHP unit, WordPress integration | Prepare | Inject a failure at the chosen step once (site record save, file creation, plane write, locking check, `failed` save together with file creation, `staging` save), then prepare normally. Place a colliding file for the last case. |
| AC-13, AC-14, AC-16, AC-19, AC-20, AC-22, AC-23, AC-26 | PHP unit or WordPress integration | Shared operations | Fixed posts and vectors as stated. AC-14 overwrites the planes before writing. AC-23 writes corrupt rows with direct SQL. AC-26 tampers with the site record. |
| AC-15, AC-18 lock, AC-24 | WordPress integration | Replace and read in two processes | Two PHP processes started together, as in the existing race worker. One holds a write transaction for a timed interval in AC-18. Repeat AC-15 20 times. Measure the AC-18 duration around the call. In AC-24, the writer reports its commit count and the reader records each call's start and end, so the overlap condition can be asserted. |
| AC-17, AC-18 full disk, AC-20 failure, AC-21 failure | PHP unit | Shared operations | Inject a failing statement once at the chosen point. Limit the page count for the full-disk case. |
| AC-21 volume | WordPress integration (slow group) | Clear | 100,000 fragments written in large transactions. |
| AC-25 | WordPress integration | Shared operations | Two sites, as two blogs or two table prefixes, sharing one private directory, plus a staging generation for site A. Compare file hashes. |
| AC-27 | PHP unit, WordPress integration | Same as each referenced criterion | Assert on message text and error data. Search messages for `jet-ai-search-`, the token, the storage paths and SQL keywords. |
| AC-29 | WordPress integration | `mysql_scan` export, target `replace_post_fragments()`, activate | `mysql_scan` on the MySQL 9 test database with two post types. |
| AC-30 | PHP unit, WordPress integration | `search()` on the live strategy; `pre_get_posts` | Unit: usable live strategy with statement logging on the SQLite connection. WordPress: `sqlite_buckets` active, a controlled embedding response and a keyword-matching visible post. |
| AC-35 | WordPress integration | Probe, strategy resolution, shared operations | Copy the generation and companion files with no writer running. Use a directory symlink for the alias case and an `upload_dir` filter for the public case. |
| AC-31 | WordPress integration | Shared operations on a resolved strategy | Scratch table created before `START TRANSACTION`. Record `$wpdb` queries during the calls. Assert after `ROLLBACK`. |
| AC-32 | Manual QA | HTTP GET of the file and folder URLs | Steps: on a disposable Apache 2.4 site with `AllowOverride All`, build the HTTP fixture from the acceptance criteria (prepare, populate and activate a public-mode generation, then set `sqlite_buckets` active), read the folder and file names from the uploads directory, then request both URLs from a logged-out client. Expected: 403 for both, with no SQLite bytes in either body. |
| AC-34 | Manual QA | HTTP GET of the file, folder, `.htaccess` and `index.php` URLs | Steps: on a disposable Nginx site (a new LocalWP site uses Nginx), build the HTTP fixture from the acceptance criteria. Request the generation file's URL from a logged-out client (expected: served, which confirms the exposure). Add the rule shown in the setup steps to the server block (in LocalWP, `conf/nginx/site.conf.hbs`), restart the site, and request all four URLs again. Expected: 403 for each, with no SQLite bytes in any body. |

---

## Open questions / TODO

- None.
