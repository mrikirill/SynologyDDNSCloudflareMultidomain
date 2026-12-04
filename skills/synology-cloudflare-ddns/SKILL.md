---
name: synology-cloudflare-ddns
description: Install, configure, update, uninstall, and troubleshoot Cloudflare Dynamic DNS (DDNS) on Synology DSM 6/7 and SRM using mrikirill/SynologyDDNSCloudflareMultidomain (multidomain, subdomains, wildcards, IDN, dual-stack IPv4/IPv6). Use whenever a user asks to set up Cloudflare DDNS on a Synology NAS or router, survive DSM updates, work around the 256-character domain limit, or debug Synology DDNS response codes (good, badauth, notfqdn, nohost, badparam, badagent, 911).
---

# Synology Cloudflare DDNS (Multidomain)

Guide for installing, configuring, and troubleshooting [SynologyDDNSCloudflareMultidomain](https://github.com/mrikirill/SynologyDDNSCloudflareMultidomain) on Synology **DSM 6 / DSM 7** and **SRM**.

## Critical Rules (Avoid Common Pitfalls)

1. **Never leak secrets:** Never echo, print, commit, or paste the user's Cloudflare API Token into logs, issues, or command summaries. When debugging over SSH, pass the token via a shell variable or prompt the user rather than leaving it in plain text where avoidable.
2. **v2 Field Mapping (do NOT use legacy v1 layout):**
   - **Service provider:** `Cloudflare`
   - **Hostname:** Any non-empty placeholder label (e.g. `Cloudflare`) — ignored by the script.
   - **Username/Email:** Pipe-separated (`|`) domains, e.g. `example.com|sub.example.com|*.example.com` (max 256 chars). Do **not** use `---` or put an email here.
   - **Password/Key:** Cloudflare **User API Token** (not Global API Key, not Account API Token).
3. **Cloudflare prerequisites:**
   - Token must be a **User API Token** from `https://dash.cloudflare.com/profile/api-tokens` with **Zone > Zone > Read** and **Zone > DNS > Edit** permissions scoped to the target zone(s). Account API Tokens and Global API Keys fail with `badauth`.
   - Matching `A` (and optional `AAAA`) DNS records must **already exist** in Cloudflare. The script updates existing records and never creates new ones. It preserves existing TTL and Cloudflare Proxy (orange cloud) settings.
4. **POSIX `sh` on SRM:** Synology SRM does not ship `bash`. Always invoke `install.sh` with `sh`, and run as `root` on SRM (`sudo` on DSM SSH).
5. **IPv4-only 4th CLI argument:** When invoking `cloudflare.php` manually, the 4th argument must always be an **IPv4** address. Never pass an IPv6 address there (`badagent`); IPv6 is auto-detected via `https://api6.ipify.org`.

## Installation & Lifecycle

### Option A: No-SSH via Synology Task Scheduler (Recommended)
Guide the user to **Control Panel > Task Scheduler > Create > Scheduled Task > User-defined script**:
- **General:** Task name `Install Cloudflare DDNS`, User `root` (required), uncheck **Enabled** for one-time run.
- **Task Settings > Run command:**
  ```sh
  wget https://raw.githubusercontent.com/mrikirill/SynologyDDNSCloudflareMultidomain/master/install.sh -O /tmp/install.sh && sh /tmp/install.sh
  ```
- Save, select the task, click **Run**, and check **Action > View Result**.
- **Survive DSM/SRM updates automatically:** Create a **Triggered Task > User-defined script** with Event set to **Boot-up** (User `root`) running the same command so `/usr/syno/bin/ddns/cloudflare.php` and `/etc.defaults/ddns_provider.conf` are restored automatically after OS updates.

### Option B: Over SSH
- **DSM** (admin user with `sudo`):
  ```sh
  wget https://raw.githubusercontent.com/mrikirill/SynologyDDNSCloudflareMultidomain/master/install.sh -O /tmp/install.sh && sudo sh /tmp/install.sh
  ```
- **SRM** (connected as `root`):
  ```sh
  wget https://raw.githubusercontent.com/mrikirill/SynologyDDNSCloudflareMultidomain/master/install.sh -O /tmp/install.sh && sh /tmp/install.sh
  ```

### Check Status, Update, or Uninstall
- **Check installation status:**
  ```sh
  wget https://raw.githubusercontent.com/mrikirill/SynologyDDNSCloudflareMultidomain/master/install.sh -O /tmp/install.sh && sh /tmp/install.sh --status
  ```
  (Or inspect `/usr/syno/bin/ddns/cloudflare.php` permissions `755` and the `[Cloudflare]` block in `/etc.defaults/ddns_provider.conf`.)
- **Update:** Re-run the install command; it downloads the latest release of `cloudflare.php` and replaces `[Cloudflare]` cleanly.
- **Uninstall:** Remove the Cloudflare entry in DSM/SRM DDNS UI first, then run:
  ```sh
  wget https://raw.githubusercontent.com/mrikirill/SynologyDDNSCloudflareMultidomain/master/install.sh -O /tmp/install.sh && sudo sh /tmp/install.sh --uninstall
  ```
  (Omit `sudo` on SRM or when running as `root`.)

## Configuring DSM / SRM UI

Open **Control Panel > External Access > DDNS** (DSM) or **Network Center > Internet > QuickConnect & DDNS > DDNS** (SRM) > **Add**, fill in the v2 fields above, click **Test Connection** (expect **Normal**), then **OK**.

### Working Around the 256-Character Domain Limit
If the pipe-separated domain list exceeds 256 characters:
1. **Wildcard or CNAME consolidation:** Use `*.example.com` (with a wildcard `A` record in Cloudflare) or point subdomain `CNAME` records to one DDNS-updated `A` record.
2. **Second provider block:** Append `[Cloudflare2]` pointing to `/usr/syno/bin/ddns/cloudflare.php` in `/etc.defaults/ddns_provider.conf`.
3. **Scheduled CLI run (unlimited domains):** Run as a `root` Task Scheduler script:
   ```sh
   IP=$(curl -fsS https://api.ipify.org)
   /usr/bin/php -d open_basedir=/usr/syno/bin/ddns -f /usr/syno/bin/ddns/cloudflare.php "domain1.com|sub.domain2.com|*.domain3.com" "$CF_API_TOKEN" "Cloudflare" "$IP"
   ```

## Debugging & Diagnostics

Run `cloudflare.php` directly over SSH with `CF_DDNS_DEBUG=1` to see detailed diagnostics on `stderr` while preserving the exact Synology status code on `stdout` (the API token is never printed):

```sh
CF_DDNS_DEBUG=1 /usr/bin/php -d open_basedir=/usr/syno/bin/ddns -f /usr/syno/bin/ddns/cloudflare.php "domain1.com|sub.domain2.com" "$CF_API_TOKEN" "Cloudflare" "1.2.3.4"
```

### Synology Output Code Reference

| Code | Meaning | Fix |
| :--- | :--- | :--- |
| `good` | Updated successfully (or IP unchanged; no-op skipped). | None needed. |
| `badauth` | Token verification failed or Cloudflare API unreachable. | Verify it is a **User API Token** (not Account Token / Global API Key), not expired, and the NAS can reach `https://api.cloudflare.com` (check DNS, firewall, TLS). Use `CF_DDNS_DEBUG=1` to see the exact cURL/API error. |
| `notfqdn` | No valid hostnames parsed from **Username/Email**. | Remove spaces, fix typos, separate multiple domains with `|` (not `---`), ensure valid FQDN or `*.domain.tld`. |
| `nohost` | No active zone or existing `A`/`AAAA` record found. | Confirm the zone is active, token has `Zone:Read` + `DNS:Edit` on that zone, and `A` (and optional `AAAA`) records already exist in Cloudflare. |
| `badparam` | Wrong argument count (`$argc !== 5`). | Pass all 4 arguments after the script path (`domains`, `token`, `hostname`, `ipv4`). |
| `badagent` | Cloudflare rejected the DNS `PATCH` request. | Verify `Zone:DNS:Edit` permission, confirm the domain is not a restricted free TLD (`.cf`, `.ga`, `.gq`, `.ml`, `.tk` — Cloudflare error `1038`), and confirm arg 4 is IPv4 (not IPv6). |
| `911` | Network or Cloudflare API error while listing DNS records. | Check NAS internet connectivity, DNS resolution, and Cloudflare API status. |

## Frequent Issues & Quick Checks

- **`Cloudflare` missing in Service Provider dropdown:** Close and reopen DDNS settings (or reboot), verify `/usr/syno/bin/ddns/cloudflare.php` exists with `755` permissions, and verify `[Cloudflare]`, `modulepath=`, and `queryurl=` are on separate lines in `/etc.defaults/ddns_provider.conf` (re-running `install.sh` fixes formatting).
- **Missing or stuck on *Loading* after DSM/SRM update:** Synology resets `/usr/syno/bin/ddns/` and `/etc.defaults/ddns_provider.conf` on OS upgrades. Re-run `install.sh` and set up the Boot-up Triggered Task.
- **IPv6 / `api6.ipify.org` unreachable:** Expected on IPv4-only networks (`api6.ipify.org` only has `AAAA` records). The script safely skips `AAAA` updates and updates `A` records normally.
- **Reachable on cellular/VPN, unreachable on LAN Wi-Fi:** Router NAT loopback (hairpinning) issue, not DDNS. Enable NAT loopback or split-horizon local DNS.
- **Cloudflare Proxy (orange cloud) breaks DSM port 5000/5001:** Cloudflare only proxies standard HTTP/HTTPS ports (`80, 443, 8080, 8443, 2052, 2053, 2082, 2083, 2086, 2087, 2095, 2096, 8880`). Route DSM through port `443` via DSM Reverse Proxy or disable proxying (grey cloud) on the record.
