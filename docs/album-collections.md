# Album collections — #122 and #304

Status: #122 established collections. #304 adds many-to-many membership and independently ordered child lists.

## Client-facing contract

- A collection is a logical parent, never a photo album. One level only.
- Parent page uses the current header, page title, breadcrumbs, Bootstrap grid, footer and protected cover cards.
- Child pages keep the current album header, viewer, favorites and download controls. Extend the existing breadcrumb with a real link to the parent **only if the viewer may access it**. Separate URLs preserve browser Back.
- Any authorized collection code unlocks its children for **viewing**, not downloads or sharing. A child may belong to several collections; other collections are not revealed without independent permission. A child code unlocks only its child. Codes are unique over both types.
- Client My Albums lists an authorized collection once rather than duplicating all its children. A child accessible independently appears on its own if the parent is inaccessible. No sibling/parent information leaks via direct URLs or APIs.
- Newly uploaded photos are immediately visible to already authorized clients.

## Administration contract

- Existing admin and uploader tables, album modals, file-upload components and workflows remain the foundation.
- Admins manage any collection and membership. Uploaders can create/edit/delete their own **unshared** collections, organize albums they own, and upload images; they cannot set access codes or sharing/download grants.
- A collection with a code or explicit client assignment is shared; only admins may attach, detach or move children of a shared collection. When either source or target is shared, membership moves are admin-only.
- Reordering is drag-and-drop with keyboard-accessible controls; order persists, newly attached children go last.
- The existing **Edit Collection** modal is the canonical place to see all child albums, attach/create new ones, and remove an album. Removing a member uses the same authorized set-parent endpoint, confirms loss of inherited viewing access, and never deletes an album or its photos. Shared-collection uploaders see the child list without removal controls.
- The collection editor uses **Add New Album** (not “child”), supports drag-and-drop and accessible up/down reordering through the existing reorder API, and preserves the currently displayed collection page when saving metadata. The collection title, description, date, and breadcrumb update in place.
- Admins can open the existing album editor directly from each collection card or an expanded child row. Individual album changes update visible collection card names in place; only server-authorized users see those edit controls.
- Expanded management rows use compact, aligned columns for description, date, photo count, thumbnail status, last access and individual code. Sensitive code and last-access metadata remain administrator-only; uploader management responses omit them, and clients receive no management fields. Drag-and-drop and keyboard move controls remain available to authorized managers.

- Deleting a collection **only** deletes that grouping. All child albums, photos, favorites, individual codes, and memberships in other collections survive. Albums with no remaining memberships become standalone. Show explicit confirmation of lost inherited access, never offer a cascading delete.
- Attaching to an additional collection preserves all current memberships plus the album's ID, images, favorites, owner, code, direct URL and individual permissions. Detaching one specific membership preserves the others. Inherited viewing access is recalculated.
- Every individual album has its own automatic cover (first photo), optionally selected from images already in that album. Collection pages show each child album's cover; there is no redundant collection-level cover picker. No separate cover upload in #122.
- Expanded management rows retain per-child thumbnail generation status (Ready, Missing, N/A), using the same state calculation as standalone album rows.
- Covers must be served with server-side viewing authorization and protected, bounded derivatives only. Missing or incomplete thumbnails show an actionable unavailable state instead of a blank selectable choice. The verified 1600px derivative is a fallback only for completed migrations with preserved originals in full/. Do not reuse the public image-crop endpoint as a protected image endpoint.

## Test-first acceptance matrix

| Layer | Required cases |
| --- | --- |
| Unit | Admin/uploader/guest policy, ownership, shared-source/target move, code-change restriction, ordering validation |
| Integration | Parent/child identity and access inheritance, code uniqueness, no nested collections, stable IDs, safe detach/delete, cover reference and fallback |
| API | Methods and CSRF, anonymous/guest/user/uploader/admin auth, malformed or missing IDs, code collisions, shared collection mutation denial, ordering, deletion, no accidental new download rights |
| Page/HTTP | Parent/child pages, theme/header/footer/breadcrumbs, empty collection, unauthorized navigation, no leakage of protected image paths |
| Jest | Collection table rendering, single entry/no duplicates, modal reuse, reorder success/error and rollback, cover picker interactions |
| Behat | Parent code -> collection -> child -> browser Back; child-only access does not reveal parent; admin and uploader lifecycle; reorder persistence; protected cover |
| Existing regression | Standalone albums, uploaders' upload workflow, favorites, sharing, downloads, lazy loading, thumbnail protection |

Test implementation must precede each production slice; do not claim the feature complete until all layers and CI are green.

## Deferred follow-up

- Collection-wide favorites and Download All need separate UX/API design: aggregate across child albums without granting or implying new permissions, verify authorization on every image, and preserve each child's current download/share restrictions. Not part of #122.

## Multiple collection memberships — #304

- `album_collection_memberships(collection_id, album_id, sortOrder)` is the
  authoritative source of grouping and independent ordering. The composite
  primary key prevents duplicate membership, and foreign keys delete only
  membership rows when an album/collection is removed.
- `bin/sql/056_album_collection_memberships.sql` copies legacy `albums.parent`
  records into the join table, preserves their positions, and clears **only
  successfully migrated** old links. Running the setup again must not resurrect
  a detached album. Deprecated columns are retained for compatibility with
  earlier schema scripts, but are never read or written for current membership.
- The existing set-album-parent endpoint attaches when `parent` is provided.
  Detaching requires a distinct `collection` ID plus blank `parent`, so no
  request can accidentally remove unrelated memberships.
- The collection editor's filterable picker calls
  `GET /api/get-attachable-albums.php?collection=ID`. It returns authorized
  non-collection albums not already members of the **selected** collection,
  including albums already in other collections. Its 100-result initial
  display and persistent filter remain intact.
- Only administrators may modify shared collection memberships. Uploaders may
  manage their own unshared collections and albums, not other owners' albums.
  A parent code only grants child viewing; download/share authorization remains
  per album/image.
- Child album breadcrumbs show **only the collection the user navigated from**,
  via a validated `collection=ID` URL parameter. Direct album links show no
  arbitrary parent; stale/unrelated/inaccessible collection contexts are ignored.
  The server checks real membership and current collection viewing permission,
  without disclosing inaccessible collection names or IDs.
- Regression coverage spans migration-backed database setup, PHP membership/
  access/order tests, API mutations and listing, Page/HTTP breadcrumb isolation,
  JS filtering/AJAX flows and a browser scenario that adds an existing child to
  another collection.

## Collection downloads (#300)

The collection page uses the shared album sticky breadcrumb utility. Its action
bar offers **Download All**, with responsive wrapping.

**Downloads:** `GET /api/get-collection-download-preview.php` reports how many
images are eligible by gallery. Collection access alone does not grant
download rights; each child/image uses its own explicit download rights,
or an administrator/uploader's existing management privilege. Anonymous
public grants must identify an album, not globally unlock all originals.
`POST /api/prepare-collection-download.php` requires same-origin/CSRF
protection and prepares only eligible originals in a ZIP outside the web
document root. The one-use URL returned is bound to the browser session
and its viewer identity. `GET /api/download-collection-file.php` rechecks
the current membership and every selected image's rights/location before
serving the ZIP. After a permission change, the user must prepare a new ZIP.
Albums are grouped in the archive; identically named galleries have distinct
folders and all filenames include their image IDs.

Archive generation is deliberately bounded: no more than 1000 **eligible**
images per download and 2 GiB per archive, at most eight pending archives
and 8 GiB of queued ZIP content globally. A collection may contain 10,000+
images: the preview reports totals and per-album eligibility without
stat-ing or reading original files. Size and available storage are validated
only when preparing the archive, so opening the dialog remains responsive. Only an archive that fits the limit is
prepared. When too many images are eligible, the visitor must download
individual galleries; a large view-only collection remains fully browsable.
Private archives expire after 10 minutes, are removed after successful
delivery, and use the existing delayed-cleanup shell mechanism to prevent
abandoned downloads from accumulating. The site uses ZIP stored entries to
avoid recompressing JPEGs.

**Coverage and TDD:** Focused Jest and PHP integration/unit tests were authored
before the stage 1–3 implementations. After shared helper extraction, album and
collection suites run against the same sticky breadcrumb, download terms and
archive cleanup helpers. API, HTTP Page and Behat scenarios cover authorized
and denied user flows, including code-only download denial.

## Consistent download dialogs (#310)

The album download dialog previews the **selected** photo count and the
number currently eligible under the album's existing individual/public rights.
`GET /api/get-album-download-preview.php` returns counts only, never original
paths; it supports all photos, favorites and a single photo sequence. The
existing album download endpoint remains authoritative for actual delivery.
Album and collection dialogs share license text, the "eligible of total"
summary wording and explicit terms acceptance. This UI change does **not**
grant new rights or replace the legacy album ZIP/email workflow.

### Intentional archive differences
- **Individual albums** still use `download-selected-images.php` and the
  existing ZIP publishing flow. For more than 100 originals, the job runs
  asynchronously and offers an **email notification with a ready-download
  link**; existing download history and email notifications remain intact.
- **Collections** build bounded ZIP archives outside the public document root.
  These use a 1,000-image/2-GiB limit, session-bound one-use tokens,
  authorization rechecks when serving, and expiry/cleanup. Oversized
  collections direct visitors to download individual albums.
- Both dialogs summarize **current** entitlements; the server checks again
  when it handles the download. A preview is not a permanent grant.
- Automated coverage protects the album email-link workflow, collection
  private ZIP/token lifecycle, and the download rights/preview contract across
  guest, public, client, admin, uploader, and individual-image grants.
- Download API errors are rendered as text instead of HTML to avoid executing
  untrusted response content.
