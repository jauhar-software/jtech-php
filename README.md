# jauhar/jtech — Jtech Core Engine

Core engine untuk aplikasi **Jtech PHP REST API**: router + middleware pipeline,
ORM/query builder gaya Laravel (kustom, tanpa dependensi framework lain),
migrasi, validator, auth Bearer/JWT, cache, dan HTTP client keluar.

Framework aplikasi jadi (scaffold, CLI `php jtech`, contoh auth & CRUD) ada di
repo terpisah: [jtechverse/jtech-php-rest-api](https://github.com/jtechverse/jtech-php-rest-api).

## Install

```bash
composer require jauhar/jtech:^1.0
```

Syarat: PHP ≥ 8.2 dengan ekstensi PDO. Dependensi runtime: `nesbot/carbon`
(dipakai `Jtech\Auth\Bearer` untuk expiry token).

## Komponen utama

| Namespace | Isi |
|---|---|
| `Jtech\Application` | Bootstrap app: load `.env`, timezone, koneksi DB (`config/db_connection.php`), exception handler, registrasi middleware global + alias, dispatch route |
| `Jtech\Http\Route` | Router: group prefix, `{param}` + `where*`, model binding implisit, injeksi `Request`/DI via reflection, `apiResource`, named route |
| `Jtech\Http\Request` / `Response` | Input (query+POST+JSON), file upload, bearer token, user hasil auth; envelope JSON `{success, message, data}` + `paginateResponse()` |
| `Jtech\Http\Validator` | `required, string, numeric, integer, boolean, array, in:, min:, max:, unique:, exists:` |
| `Jtech\Database\Model` / `QueryBuilder` | Relasi dot-notation, casts, timestamps, ULID (`$usesUlids`), soft deletes opsional, `paginate()` |
| `Jtech\Database\Blueprint` / `Migrator` / `Schema` | Migrasi file `return new class extends Migration`, PK ULID via `$table->ulid('id')->primary()` |
| `Jtech\Middleware\*` | `auth` (Bearer), `JwtAuthMiddleware`, `throttle`/`throtle`, `role:admin\|manager`, CORS, validation exception. Driver rate-limit bisa `file` (default aman) atau `database` (tabel `rate_limits`) |
| `Jtech\Auth\Jwt` | JWT HS256 dengan secret dari `JWT_SECRET`/`APP_KEY` |
| `Jtech\Auth\Bearer` | Bearer token HMAC bersecret server, diverifikasi ke hash token yang tersimpan |
| `Jtech\Http\Requestor` | HTTP client fluent untuk memanggil API upstream |
| `Jtech\Schedule\*` | Task scheduler: `Scheduler`, `ScheduledEvent` (callable/command + helper `everyMinutes/hourly/dailyAt/weeklyOn/...`), parser cron 5-field `CronExpression`, script `src/Console/schedule.php` (`run`/`list`, dedupe per menit) |
| `Jtech\Support\*` | `Env` (parser `.env` sendiri, variabel proses menang), `Cache`, `Logger`, `Hash` (enkripsi AES-256-GCM), `Ulid`, `Str`, `Arr`, `Collection` |

## Kontrak auth (yang diasumsikan middleware bawaan)

Middleware `auth`/JWT mengharapkan model aplikasi `App\Models\User` dengan:

- kolom `is_active` (opsional; bila tidak ada dianggap aktif) dan `role` (untuk middleware `role`),
- method `isActive(): bool` (opsional, dipakai bila ada),
- relasi `apiToken()` ke `App\Models\ApiToken` dengan kolom `token` berisi
  `hash('sha256', $plaintextToken)`, `expires_at`, `last_used_at`.

Contoh implementasi lengkap ada di scaffold jtechverse/jtech-php-rest-api
(register/login/me/logout + CRUD user).

## Changelog

### v1.1.2

- Koreksi test suite untuk semantik `force` v1.1.1 (tidak mengubah kode runtime).

### v1.1.1

- `Scheduler::runDue($now, force: true)` kini menjalankan **semua** event
  (trigger manual/testing), bukan hanya melewati dedupe pada event yang due.

### v1.1.0

- Fitur baru **schedule**: `Jtech\Schedule\Scheduler` + `ScheduledEvent`
  (callable PHP atau command CLI `php jtech <cmd>`, helper interval
  `everyMinute(s)`, `hourly(At)`, `daily(At)`, `weekly(On)`, `monthly(On)`,
  `weekdays`, `weekends`), parser cron mandiri `CronExpression`
  (range/list/step + semantik DOM/DOW klasik), dan script console
  `src/Console/schedule.php` (`run [--force]`, `list`) yang memuat definisi
  dari `app/Schedule/schedule.php`. Dedupe per-menit mencegah eksekusi ganda
  saat `schedule:run` dipanggil cron tiap menit. Contoh implementasi ada di
  scaffold jtechverse/jtech-php-rest-api (`php jtech schedule:run|list`).

### v1.0.3

- `BearerAuthMiddleware` kini me-reload user penuh dari DB setelah verifikasi
  (sebelumnya controller menerima model hasil hydrate parsial dari
  `Bearer::verify()` tanpa kolom selain payload, mis. tanpa `email`).
  Payload `Bearer::verify()` juga kini menyertakan `email` bila ada.

### v1.0.2

- `Auth\Bearer::verify()` kini mewajibkan baris `api_tokens` dengan hash token
  yang cocok (sebelumnya token tanpa baris DB tetap lolos bila HMAC benar,
  sehingga logout tidak mematikan token).

### v1.0.1

- **Fix kritis:** `Database\Model` dan `Database\QueryBuilder` sebelumnya kosong
  (0 byte) di v1.0.0 — isi dipulihkan, file `* copy.php` dihapus.
- `Application`: load `.env` + timezone, path route absolut/relatif aman,
  middleware global didaftarkan sebelum routes di-require, callback middleware
  yang mengembalikan `null` tidak lagi `TypeError`.
- Tambah `Middleware\RoleAccessMiddleware` (alias `role`) dan script
  `src/Console/migrate.php` yang bisa dipakai dari layout vendor.
- `Auth\Bearer`: signature kini dikunci secret server (`JWT_SECRET`/`APP_KEY`)
  dan diverifikasi terhadap hash token tersimpan (sebelumnya bisa dipalsukan
  hanya dengan user_id). Token lama v1.0.0 menjadi tidak valid — user login ulang.
  Verifikasi juga mewajibkan baris `api_tokens` ada dengan hash yang cocok,
  supaya logout/rotasi token benar-benar mematikan token lama.
- `JwtAuthMiddleware`: perbaiki logika cek user aktif (`&&` → pemisahan yang benar).
- `Route::dispatch()`: handler `fallback()` kini benar-benar dipakai; respons
  404 memakai envelope standar `{success:false, message}`.
- `Migrator`: tabel tracking `migrations` kini driver-aware (SQLite/pgsql jalan).
- Path `storage/*` mengikuti `ROOTPATH` supaya benar saat package di `vendor/`.
- `nesbot/carbon` pindah ke `require` (sebelumnya hanya `require-dev`).
