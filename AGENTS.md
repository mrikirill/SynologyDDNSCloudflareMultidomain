# AGENTS.md

Instructions for AI coding agents working on `SynologyDDNSCloudflareMultidomain`.

## Repository Overview

- `cloudflare.php` — Single-file PHP DDNS provider executed directly by Synology DSM 6/7 and SRM.
- `install.sh` — POSIX `sh` installer/updater/uninstaller for Synology DSM and SRM.
- `tests/SynologyCloudflareDDNSAgentTest.php` — PHPUnit test suite.
- `run_tests.sh` — Local test runner (`vendor/bin/phpunit tests`).
- `README.md` & `docs/index.md` — User documentation (GitHub README + MkDocs Material site deployed via `.github/workflows/docs.yml`).
- `docs/llms.txt` — Concise LLM-friendly documentation published alongside the MkDocs site.
- `skills/synology-cloudflare-ddns/SKILL.md` — Installable end-user Agent Skill.

## Hard Constraints

1. **`cloudflare.php` must stay self-contained:**
   - Zero runtime Composer dependencies (`composer.json` is dev/test-only).
   - Must run under Synology's PHP with `-d open_basedir=/usr/syno/bin/ddns`.
   - Maintain PHP **7.4+** compatibility (CI matrix tests PHP `7.4`, `8.2`, and `8.4`). Avoid PHP 8-only syntax (e.g., `str_starts_with`, union types, `readonly`, `match`, named arguments).
2. **Strict Synology `stdout` contract:**
   - Synology passes 4 CLI arguments (`$argc === 5`): `username` (pipe-separated domains), `password` (Cloudflare User API Token), `hostname` (ignored placeholder), and `ipv4`.
   - `stdout` must output **only** one of the exact `SynologyOutput` codes (`good`, `badauth`, `notfqdn`, `nohost`, `badparam`, `badagent`, `911`). Never echo extra text or newlines to `stdout`.
   - Opt-in diagnostics (`CF_DDNS_DEBUG=1`) must write **only** to `stderr` and must **never** print or log the API token.
3. **`install.sh` must stay strict POSIX `sh`:**
   - Synology SRM does not ship `bash`. Do not use bashisms (`[[`, arrays, `local` where avoidable, `set -o pipefail`, etc.).
   - Always validate with `sh -n install.sh`.
   - Preserve idempotency for repeated runs (re-installing updates `cloudflare.php` and replaces `[Cloudflare]` cleanly).
4. **Documentation sync:**
   - When changing user-facing behavior, flags, or troubleshooting steps, update `README.md`, `docs/index.md`, `docs/llms.txt`, and `skills/synology-cloudflare-ddns/SKILL.md` together.
   - Note the formatting difference between `README.md` and `docs/index.md`:
     - `README.md` uses GitHub alert callouts (`> [!TIP]`, `> [!IMPORTANT]`, `> [!NOTE]`, `> [!WARNING]`) and image paths `docs/example*.png`.
     - `docs/index.md` uses MkDocs admonitions (`!!! tip`, `!!! warning`, `!!! note`) and image paths `example*.png`.

## Verification Before Finishing

Run all checks locally:

```sh
./run_tests.sh
sh -n install.sh
```

If Composer is installed globally or via `composer.phar`:

```sh
php composer.phar validate
```
