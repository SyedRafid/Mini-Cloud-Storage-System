# Mini Cloud Storage System

A Laravel 12 REST API that simulates a cloud file storage service. Users can upload, delete, and view file metadata under a fixed 500 MB storage quota. Includes concurrency-safe quota enforcement and file deduplication.

---

## Table of Contents

- [Tech Stack](#tech-stack)
- [Project Setup](#project-setup)
- [Database Setup](#database-setup)
- [Running the Project](#running-the-project)
- [API Reference](#api-reference)
- [Design Decisions & Assumptions](#design-decisions--assumptions)
- [Concurrency Control](#concurrency-control)
- [Deduplication Design](#deduplication-design)
- [Scaling to 100K Users](#scaling-to-100k-users)

---

## Tech Stack

| Layer      | Technology          |
|------------|---------------------|
| Framework  | Laravel 12 (PHP 8.2+) |
| Database   | MySQL 8.0+          |
| Auth       | None (not required) |

---

## Project Setup

### 1. Clone & Install

```bash
git clone https://github.com/your-username/mini-cloud-storage.git
cd mini-cloud-storage
composer install
```

### 2. Environment

```bash
cp .env.example .env
php artisan key:generate
```

Edit `.env` with your database credentials:

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=cloud_storage_system
DB_USERNAME=root
DB_PASSWORD=your_password
```

## Database Setup

```bash
# Create the database first
mysql -u root -p -e "CREATE DATABASE cloud_storage_system;"

# Run migrations
php artisan migrate

# Seed sample users (User 1, 2, 3)
php artisan db:seed
```

### Schema Overview

```
users
  id, name, email, storage_limit (bytes), storage_used (bytes)

physical_files              ← deduplication layer
  id, file_hash (SHA-256), file_size

user_files                  ← ownership layer
  id, user_id → users, physical_file_id → physical_files,
  file_name, uploaded_at, deleted_at (soft delete)
```

---

## Running the Project

```bash
php artisan serve
# API available at: http://localhost:8000/api
```

---

## API Reference

Base URL: `http://localhost:8000/api`

---

### 1. Upload File

**`POST /users/{user_id}/files`**

Upload a file record for a user. Only metadata is stored (no physical file upload).

**Request Body (JSON):**

```json
{
  "file_name": "report.pdf",
  "file_size": 10485760,
  "file_hash": "a3f1e2d4b5c6a7e8f9d0c1b2a3f4e5d6a7b8c9d0e1f2a3b4c5d6e7f8a9b0c1d2"
}
```

| Field       | Type    | Description                                      |
|-------------|---------|--------------------------------------------------|
| `file_name` | string  | Name of the file (must be unique per user)       |
| `file_size` | integer | File size in bytes                               |
| `file_hash` | string  | SHA-256 hash of file content (64-char hex)       |

**Success Response `201`:**

```json
{
  "success": true,
  "message": "File uploaded successfully.",
  "data": {
    "id": 1,
    "file_name": "report.pdf",
    "file_size": 10485760,
    "file_size_mb": 10.0,
    "file_hash": "a3f1e2...",
    "uploaded_at": "2024-01-15T09:30:00.000Z"
  }
}
```

**Error Responses:**

| Status | Scenario                              |
|--------|---------------------------------------|
| `404`  | User not found                        |
| `409`  | File with same name already exists    |
| `422`  | Storage limit exceeded / Validation   |

---

### 2. Delete File

**`DELETE /users/{user_id}/files/{file_id}`**

Soft-deletes a file and frees its storage from the user's quota.

**Success Response `200`:**

```json
{
  "success": true,
  "message": "File deleted successfully.",
  "data": null
}
```

**Error Responses:**

| Status | Scenario                        |
|--------|---------------------------------|
| `404`  | User not found                  |
| `404`  | File not found or already deleted |

---

### 3. Get Storage Summary

**`GET /users/{user_id}/storage-summary`**

Returns quota usage for a user.

**Success Response `200`:**

```json
{
  "success": true,
  "message": "Storage summary retrieved.",
  "data": {
    "storage_limit_bytes": 524288000,
    "storage_limit_mb": 500.0,
    "storage_used_bytes": 10485760,
    "storage_used_mb": 10.0,
    "storage_remaining_bytes": 513802240,
    "storage_remaining_mb": 490.0,
    "total_active_files": 3,
    "usage_percentage": 2.0
  }
}
```

---

### 4. List User Files

**`GET /users/{user_id}/files`**

Returns all active (non-deleted) files for a user.

**Success Response `200`:**

```json
{
  "success": true,
  "message": "Files retrieved successfully.",
  "data": [
    {
      "id": 1,
      "file_name": "report.pdf",
      "file_size": 10485760,
      "file_size_mb": 10.0,
      "file_hash": "a3f1e2...",
      "uploaded_at": "2024-01-15T09:30:00.000Z"
    }
  ]
}
```

---

## Design Decisions & Assumptions

### 1. Metadata-Only Storage
Physical file content is not stored. Only metadata (name, size, hash) is persisted. The `file_hash` (SHA-256) is expected to be computed client-side.

### 2. Storage Tracking via `storage_used` Column
Instead of computing `SUM(file_size)` on every request, we maintain a running `storage_used` counter on the `users` table. This gives O(1) quota lookups and avoids slow aggregation queries as files grow.

### 3. Soft Deletes
Deleted files use `deleted_at` (soft delete) rather than hard deletion. This preserves audit history. Only files where `deleted_at IS NULL` count toward storage or appear in listings.

### 4. Duplicate Filename Enforcement
Uniqueness of filename per user is enforced at the service layer (not DB unique index) to support soft deletes correctly — a user can re-upload a file with the same name after deleting the original.

### 5. Storage Limit
500 MB = 524,288,000 bytes (binary, not SI).

---

## Concurrency Control

**Problem:** Two simultaneous upload requests for the same user could both read `storage_used = 480 MB`, both see 20 MB free, and both succeed — resulting in 500 MB of overuse.

**Solution: Pessimistic Locking (`SELECT ... FOR UPDATE`)**

In `FileService::upload()`, the user row is locked at the start of the DB transaction:

```php
$user = User::lockForUpdate()->findOrFail($user->id);
```

This means:
- Request A acquires the lock and reads `storage_used`.
- Request B blocks and waits.
- Request A commits, updating `storage_used`.
- Request B unblocks, re-reads the **updated** `storage_used`, and correctly rejects if quota is exceeded.

This guarantees the 500 MB limit is never violated under concurrent load, at the cost of serializing uploads per user (which is acceptable — parallel uploads per user are rare).

---

## Deduplication Design

**Schema:**

```
physical_files (one per unique file_hash)
    └── user_files (one per user ownership)
```

**How it works:**

1. On upload, check if `physical_files.file_hash` already exists.
2. **If YES (duplicate):** Reuse the existing `physical_file` record. Create a new `user_files` record for this user. **Charge 0 bytes** to the user's quota (content is already stored).
3. **If NO (new file):** Create a new `physical_files` record. Create a `user_files` record. Charge `file_size` bytes to the user's quota.

**On delete:**
- The user's `user_files` record is soft-deleted.
- Storage is only freed from the user who was originally charged (the first uploader).
- The `physical_files` record is never deleted (could be extended with reference-counting in the future).

**Example:**
- User 1 uploads `video.mp4` (hash: `abc123`, 200 MB) → charged 200 MB.
- User 2 uploads same `video.mp4` (hash: `abc123`) → charged 0 MB (dedup hit).
- Both see the file in their file list with correct metadata.

---

## Scaling to 100K Users

| Challenge | Solution |
|-----------|----------|
| **Quota lookups** | `storage_used` counter on users row = O(1), no aggregation needed. Add index on `users.id`. |
| **Concurrent uploads** | Per-user row locking is already scoped — 100K users means 100K independent locks, no global bottleneck. |
| **File listing queries** | Index on `(user_id, deleted_at)` on `user_files` ensures fast per-user queries. |
| **Deduplication at scale** | Index on `physical_files.file_hash` (already unique) = O(log n) hash lookup. |
| **Database read scaling** | Add read replicas. Route `GET` requests (list files, storage summary) to replicas; route `POST/DELETE` to primary. |
| **Horizontal API scaling** | Stateless API — deploy multiple Laravel instances behind a load balancer (Nginx/ALB). Sessions are not used. |
| **Queue heavy work** | If real file processing is added later, dispatch to Laravel queues (Redis + Horizon) to avoid blocking HTTP requests. |
| **Caching** | Cache `storage-summary` responses per user in Redis with short TTL (e.g., 5s) to handle burst reads without hitting DB. |
| **Partitioning** | At very large scale (10M+ files), partition `user_files` by `user_id` range or hash for query performance. |
