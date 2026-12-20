# Azzurro Hotel Operations (Laravel)

A Laravel application starter for the Azzurro Hotels interview API. It includes:
- Server-side API client (Bearer token read only from `.env`)
- Dashboard, room board, arrivals, housekeeping, guest inbox, repairs and notice views
- Event polling with cursor persistence
- Rule-based room suitability and allocation helpers
- Queue/scheduler foundations and audit logging
- CSRF-protected web actions and validation

## Requirements
- PHP 8.3+
- Composer
- Laravel 12 (or a compatible Laravel release)
- MySQL 8 / MariaDB
- Node.js 20+ and npm

## Install
1. Create a fresh Laravel app:
   ```bash
   composer create-project laravel/laravel azzurro-hotel-ops
   ```
2. Copy the contents of this starter ZIP into that Laravel project, merging folders.
3. Install frontend dependencies and build:
   ```bash
   npm install
   npm run build
   ```
4. Configure `.env`:
   ```dotenv
   HOTEL_API_BASE_URL=https://ai-interview.azzurrohotels.com/api/hotel/v1
   HOTEL_API_KEY=PASTE_YOUR_KEY_HERE
   HOTEL_POLL_SECONDS=10
   ```
   Do not commit `.env`. Do not put the API key in JavaScript, Blade, localStorage, or source control.
5. Configure database and run:
   ```bash
   php artisan key:generate
   php artisan migrate
   php artisan storage:link
   ```
6. Create an admin account:
   ```bash
   php artisan make:filament-user
   ```
   This starter uses Laravel's built-in authentication scaffolding assumptions; if using Breeze, install it:
   ```bash
   composer require laravel/breeze --dev
   php artisan breeze:install blade
   npm install && npm run build
   ```
7. Run:
   ```bash
   php artisan serve
   php artisan queue:work
   php artisan schedule:work
   ```

## API integration
The app calls only the documented endpoints:
- `GET /status`, `/rooms`, `/bookings`, `/events?after=N`
- `POST /assign`, `/clean`, `/repair`, `/reply`

The integration service treats the remote API as the source of truth. The local database stores event cursors, audit history and operational work state. The API key is sent only from the Laravel server using `Authorization: Bearer ...`.

## Safety and operational notes
- The first deployment should run in **manual approval mode**. Review suggested room allocations and replies before enabling automatic actions.
- Booking reports refresh hourly. Arrival and checkout events should trigger a fresh room read before taking action.
- Do not infer room inventory from the booking report alone.
- Room numbers are mapped by floor as `floor = intdiv(room - 1, 100)` for this 20-room hotel (e.g. 304 => floor 3); confirm actual room IDs from `/rooms`.
- Room type mapping is based on the last digit: 1/2 single, 3/4 double, 5 family. Unknown suffixes are treated as unknown, not guessed.
- Step-free guests are restricted to floor 1.
- Comments require human-readable interpretation. This starter exposes a suitability evaluator hook; add explicit phrase rules and test them against the actual booking comments before enabling automatic assignment.
- Hotel time is not wall-clock time. All deadlines must be calculated from the latest `hotel_time` returned by the API. The 06:00–22:00 hotel day is 16 hours. Confirm whether the API advances hotel time while the hotel is closed before production scheduling.
- Refunds are never promised. Any refund request or safety concern must set `escalate=true`.
- The API does not expose manager/refund approval. The app never initiates refunds.

## Production hardening checklist
- Put the app behind HTTPS.
- Enable Laravel authentication, role-based access (manager, front desk, housekeeping, maintenance, read-only).
- Require MFA for managers.
- Restrict API actions by role and log actor, request, response and timestamps.
- Add rate limiting and idempotency guards around mutating actions.
- Use a dedicated least-privilege database user.
- Back up database and protect logs from public access.
- Keep API key in a secret manager in production and rotate it if exposed.
- Add monitoring for poll failures, stale hotel time and missed deadlines.
