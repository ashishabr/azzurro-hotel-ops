# Security notes

- The API token is a server secret. Keep it in `.env` locally and a secret manager in production.
- Never paste it into frontend code, browser requests, screenshots, logs, Git commits or issue trackers.
- The token was shared in a chat while configuring the integration. Rotate it if it is a live credential and use the replacement only in your deployment environment.
- All mutating routes require authentication and CSRF protection.
- Add role authorization policies before enabling housekeeping or maintenance staff accounts.
- Validate room suitability against fresh API state immediately before assignment.
- Use request throttling and an application-level lock for simultaneous assignments / dispatches.
- Store only the minimum guest data needed; restrict access and retention.
- Do not log Authorization headers or full guest message content unless required for an audited operational purpose.
