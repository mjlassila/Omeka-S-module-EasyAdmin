# Regenerating managed thumbnails

Use **Check and fix → Thumbnails (derivatives) → Rebuild**. Start with a
small media ID range. Select **Stored originals (any ingester)** for media
with a managed original, including uploads and imports. Original staging
files and the original source URL are unnecessary. For media without
stored originals, the other ingester checkboxes retain the existing
source-fetch behavior, including IIIF, oEmbed and YouTube.

| Control | Effect |
| --- | --- |
| Only missing thumbnails | Check each configured JPEG key until a missing one is found. Recreate the entire set if any is missing. A complete set skips the original download and can repair a false database flag. |
| All thumbnails | Recreate the full set without remote existence requests. Use after changing dimensions, formats or thumbnailers, or to replace corrupt files. |
| Only originals marked without thumbnails in database | Restrict selection to records with a false flag. Leave unchecked to repair deleted objects when the flag is true. |

The separate terminal task scans the local filesystem. Use the regular
rebuild for cloud stores. EasyAdmin bulk uploads still defer generation.
The deferred job records `bulk_uploaded` after an attempt, including a
failure. Use the regular rebuild to retry.

## Requirements

No new EasyAdmin setting, migration or Composer package is required.
The CLI worker needs the configured Omeka thumbnailer and the same store
as the web process. The default local store and its subclasses use
`getLocalPath()`, including custom base paths. They need no HTTP access.

For other stores, enable PHP cURL in the worker. Omeka's store interface
offers `getUri()`, `put()` and `delete()`. AnyCloud 3.2.1 returns a public
URL from Flysystem. The worker must be able to read the exact managed
original via that URL and probe derivative URLs in missing-only mode.
Use direct HTTPS endpoints. HTTP is also accepted for internal stores.
Signed query strings are preserved, but a URL signed only for GET may
reject HEAD. Redirects and URLs with embedded credentials are rejected.
TLS verification stays enabled. The client uses cURL's environment and
honors configured CA paths, cURL proxy options and HTTP version.

This applies to AWS S3, Wasabi and, with the Allas-enabled fork, CSC
Allas, subject to the installed adapter's URL and write behavior. There
is no AWS authentication for reads in EasyAdmin. Keep private buckets
private. An adapter returning an inaccessible public URL cannot regenerate
that original. A possible separate AnyCloud change would add optional
public `readStream($key)` and `fileExists($key)` methods forwarding to
Flysystem, preserving exceptions for indeterminate results. That would
allow authenticated reads using AnyCloud's existing credentials.

## Processing and recovery

* Each worker needs space in Omeka's `temp_dir` for one remote original,
  all generated JPEGs and thumbnailer scratch space. Local originals are
  borrowed. Remote downloads stream into a unique Omeka temporary file.
  A nonempty HTTP 200 response is required. The job rejects HTML and
  checks stored size and SHA-256 when available, hashing in the write
  callback. Without known metadata, a server that silently serves a wrong
  but complete file may go undetected.
* In missing-only mode, HEAD 200/206 indicates existence. For 405/501 the
  worker requests byte 0 and stops at the first response chunk even if
  the server ignores Range. Only 404 establishes absence. S3 can report
  403 for a missing object. A 401/403, 429, server error, redirect or
  network failure stops that record, preserving its flag. Check the
  endpoint, permissions or throttling before retrying. If HEAD is
  unavailable and original GET and uploads work, use **All thumbnails**.
* Connection, probe and original transfer limits are 10, 30 and 1800
  seconds respectively. A transfer below one byte per second for 60
  seconds aborts. EasyAdmin does not retry managed reads automatically.
  The store's own upload retry policy still applies. Job cancellation
  takes effect between records. Avoid overlapping jobs for the same IDs.
* The job uses `original/<media filename>` and writes each configured
  `<type>/<storage ID>.jpg` through Omeka's `storeThumbnails()`. It never
  uploads the original or pre-deletes thumbnails. Temporary inputs and
  returned thumbnail paths are released even on exceptions. A killed
  worker or a third-party thumbnailer failing before returning a path may
  require normal system temporary-file cleanup.
* The report's **Exists** column can be blank when the original was not
  checked or its status is uncertain. **Failed** records keep their prior
  database state. Writes and database updates are independent. If an
  upload fails, earlier types may already have been replaced. Rerun
  **All thumbnails** for those IDs to replace a mixed set. A successful
  store call is assumed to have written the object. No read-back is
  performed during forced regeneration.

## Reproduce the integration test

Use an isolated Omeka S test installation with Common and EasyAdmin in
`modules/`, their Composer dependencies installed, PHPUnit 9, Laminas
Test 4.7, a working ImageMagick thumbnailer, and a **disposable**
`application/test/config/database.ini`. Common's bootstrap drops and
recreates the test schema. Run from the Omeka root. The test injects the
real AnyCloud provider factory's store into an isolated service container.
It uses loopback Moto with disposable test credentials and never targets
a live provider. It does not test the AnyCloud settings UI.

```sh
set -eu
work=$(mktemp -d)
export ANYCLOUD_DIR="$work/AnyCloud" SAMPLE_DIR="$work/images"
mkdir -p "$SAMPLE_DIR" "$ANYCLOUD_DIR" files/original
curl -fsSL https://codeload.github.com/mjlassila/omeka-s-any-cloud/tar.gz/5ca22d47101a58ef8ecd5c6af287a8eba1c9bf6d -o "$work/cloud.tar.gz"
tar -xzf "$work/cloud.tar.gz" -C "$ANYCLOUD_DIR" --strip-components=1
composer install --working-dir="$ANYCLOUD_DIR" --no-dev --no-interaction
python3 -m venv "$work/venv"
"$work/venv/bin/pip" install 'moto[server]==5.2.7'
AWS_EC2_METADATA_DISABLED=true S3_IGNORE_SUBDOMAIN_BUCKETNAME=true \
  "$work/venv/bin/moto_server" -H 127.0.0.1 -p 5017 >"$work/moto.log" 2>&1 &
server=$!
trap 'kill "$server"' EXIT
curl -fsS --retry 5 --retry-connrefused -X PUT http://127.0.0.1:5017/easyadmin-test
for ext in jpg png tif pdf; do
  convert -size 960x480 gradient:navy-white "$SAMPLE_DIR/sample.$ext"
done
vendor/bin/phpunit -c modules/EasyAdmin/phpunit.xml
for adapter in aws wasabi allas; do
  ANYCLOUD_ADAPTER=$adapter vendor/bin/phpunit -c modules/EasyAdmin/phpunit.xml \
    modules/EasyAdmin/tests/integration/AnyCloudTest.php
done
```

Omit unsupported formats from the loop if the installed ImageMagick
policy or delegates prevent processing them. For upstream AnyCloud,
substitute `HBLL-Collection-Development/omeka-s-any-cloud` at
`000c485441cb8213187ac7e532fcfece780f682c` and omit `allas`.

Expect one passing integration test per adapter. It ingests through
Omeka, removes each medium JPEG while keeping the flag true, runs
missing-only twice and forces a new medium constraint of 120 pixels.
It checks image URLs, dimensions, storage IDs, original hashes, absence
of local originals and temporary directory cleanup. The second
missing-only pass should show only HEADs from the job in `moto.log`.
The test's own verification also reads images. On a staging provider,
repeat the same deletion on a disposable media record, confirm the
object returns 404, run the regular rebuild and verify the resulting
JPEGs in the browser. Confirm checksums and IDs before using a larger
range.

## Compatibility notes for maintainers

The investigation used EasyAdmin 3.4.53 (`ee621c3`), BulkImport 3.4.68
(`f019e48`), AnyCloud 3.2.1 (`000c485`) and its Allas fork (`5ca22d4`).
These matched the supplied revisions. Both AnyCloud stores wrap a
protected Flysystem instance. The fork adds the Allas provider and
raises the PHP minimum to 8.0.2. Neither exposes authenticated reads.

Omeka S 4.2.1 (`7e428a3`) and the examined 4.3.0-alpha.1 head
(`bf48b3f`) have the same store contract, key layout and thumbnail
storage loop. The development downloader uses a different HTTP client
with private-address restrictions. Managed reads here use only trusted
store-issued URLs. FileSideload 1.7.1 head (`041e000`) adds copy-failure
handling since `f6bf930`. Neither its staging path nor BulkImport's
source is involved once Omeka has stored the original. This change
addresses the regeneration case in [AnyCloud issue 43](https://github.com/HBLL-Collection-Development/omeka-s-any-cloud/issues/43).
It does not change initial imports or AnyCloud's ACL policy.
