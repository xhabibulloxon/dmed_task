# Image Upload API

[![tests](https://github.com/xhabibulloxon/dmed_task/actions/workflows/tests.yml/badge.svg)](https://github.com/xhabibulloxon/dmed_task/actions/workflows/tests.yml)

A token-authenticated REST API for uploading, listing, downloading, and deleting images, built with Laravel. Uploads are deduplicated by content hash, compressed to WebP in a background queue, and served only to their owner.

**Stack:** PHP 8.3+, Laravel, Sanctum, PostgreSQL (SQLite supported), GD.

## Features

- Token authentication (Laravel Sanctum): register, login, logout
- Upload endpoint accepting **PNG/JPEG only** (validated by real content, not just extension), **max 5 MB**
- Users can only see, download, and delete **their own** images (policy-enforced; image ids are non-enumerable UUIDs)
- **Deduplication**: files are content-addressed by SHA-256 — identical bytes are stored on disk exactly once, even across different users; the file is removed only when its last reference is deleted
- **Compression**: a queued job re-encodes each upload to WebP (quality 82) and keeps whichever is smaller, records dimensions, and updates the stored metadata
- Built for volume: hash-sharded storage directories, async processing, indexed queries — no artificial daily limits

## Setup

Requires PHP 8.3+ with the `gd` extension, Composer, and PostgreSQL (or SQLite).

```bash
git clone https://github.com/xhabibulloxon/dmed_task.git
cd dmed_task
composer install
cp .env.example .env
php artisan key:generate
```

Configure the database in `.env` (PostgreSQL):

```dotenv
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=dmed_task
DB_USERNAME=postgres
DB_PASSWORD=
```

(or simply `DB_CONNECTION=sqlite` with `database/database.sqlite` created), then:

```bash
php artisan migrate
php artisan serve          # API at http://localhost:8000
php artisan queue:work     # processes image compression (separate terminal)
```

## API

All routes are prefixed with `/api/v1`. Endpoints marked 🔒 require an `Authorization: Bearer <token>` header.

| Method | Endpoint | Description |
|---|---|---|
| POST | `/register` | Create an account, returns a token |
| POST | `/login` | Returns a token |
| POST 🔒 | `/logout` | Revoke the current token |
| POST 🔒 | `/images` | Upload an image (multipart field `image`) |
| GET 🔒 | `/images` | List your images (paginated, `?per_page=`) |
| GET 🔒 | `/images/{uuid}` | Download an image |
| DELETE 🔒 | `/images/{uuid}` | Delete an image |

### Examples

```bash
# Register and grab a token
TOKEN=$(curl -s -X POST http://localhost:8000/api/v1/register \
  -H "Accept: application/json" \
  -d "name=Demo&email=demo@example.com&password=password123&password_confirmation=password123" \
  | php -r 'echo json_decode(stream_get_contents(STDIN))->token;')

# Upload
curl -X POST http://localhost:8000/api/v1/images \
  -H "Authorization: Bearer $TOKEN" -H "Accept: application/json" \
  -F "image=@photo.jpg"

# List
curl http://localhost:8000/api/v1/images \
  -H "Authorization: Bearer $TOKEN" -H "Accept: application/json"

# Download
curl -OJ http://localhost:8000/api/v1/images/<uuid> \
  -H "Authorization: Bearer $TOKEN"

# Delete
curl -X DELETE http://localhost:8000/api/v1/images/<uuid> \
  -H "Authorization: Bearer $TOKEN" -H "Accept: application/json"
```

Upload response:

```json
{
  "data": {
    "id": "019fdbae-558e-703c-8b06-ae21f62b6c3a",
    "name": "photo.jpg",
    "size": 22844,
    "mime": "image/webp",
    "width": 640,
    "height": 640,
    "status": "processed",
    "url": "http://localhost:8000/api/v1/images/019fdbae-558e-703c-8b06-ae21f62b6c3a",
    "created_at": "2026-08-07T09:40:09.000000Z"
  }
}
```

Status codes: `201` created, `200` you already uploaded this exact file (idempotent re-upload), `422` validation failure (wrong type / over 5 MB), `401` unauthenticated, `403` not your image, `404` unknown image, `204` deleted.

## Design decisions

**Content-addressed deduplication.** Every upload is hashed (SHA-256). The bytes live in one `image_files` row and one file on disk at `images/<aa>/<bb>/<hash>.<ext>`, no matter how many users upload them; each user's upload is an `images` row pointing at it. A per-user unique constraint makes re-uploads idempotent (`200` with the existing record), and deletion is reference-counted — the file leaves the disk only with its last reference. Constraint-violation races are handled with savepoint-wrapped inserts, which keeps the flow correct under PostgreSQL's abort-on-error transaction semantics.

**Queued WebP compression.** Uploads return immediately with `status: pending`; a queue job decodes the image, records its dimensions, re-encodes it to WebP, and keeps the original if WebP isn't actually smaller. The stored path/mime are updated atomically before the original is removed, so a crash mid-job never leaves the database pointing at a missing file. The original upload's hash remains the dedup key, so re-uploads of the same source file still match after conversion.

**UUID (v7) image ids.** Image ids are time-ordered UUIDs rather than auto-increment integers: they can't be enumerated or used to infer upload volume, while staying index-friendly. Route parameters are constrained to the UUID format so malformed ids are a clean `404`.

**Private storage.** Files live on a non-public disk with no direct URLs; the only path to the bytes is the authorized download endpoint, which streams from disk with the correct mime and a filename matching the stored format.

## Tests

```bash
php artisan test
```

The feature suite covers the full flow: auth, validation (type/size), dedup within and across users, WebP conversion, owner-only access, reference-counted deletion, and JSON error shapes. CI runs it against both SQLite and PostgreSQL.

## Future work

- `ETag`/`304 Not Modified` on downloads (the content hash is a ready-made ETag)
- Rate limiting on auth and upload endpoints
- Decompression-bomb guard (max pixel dimensions validation) and EXIF orientation handling during re-encode
- Scheduled command reconciling disk files against the database
- Docker Compose for one-command setup
