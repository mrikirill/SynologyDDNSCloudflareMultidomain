# Synology Cloudflare DDNS (Multidomain, Subdomain & Wildcard)

[![Latest Release](https://img.shields.io/github/v/release/mrikirill/SynologyDDNSCloudflareMultidomain?style=flat-square)](https://github.com/mrikirill/SynologyDDNSCloudflareMultidomain/releases/latest)
[![PHP Unit Tests](https://github.com/mrikirill/SynologyDDNSCloudflareMultidomain/actions/workflows/php-test.yml/badge.svg?branch=master)](https://github.com/mrikirill/SynologyDDNSCloudflareMultidomain/actions/workflows/php-test.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg?style=flat-square)](https://github.com/mrikirill/SynologyDDNSCloudflareMultidomain/blob/master/LICENSE)
[![Sponsor](https://img.shields.io/badge/Sponsor-%E2%9D%A4-EA4AAA?style=flat-square&logo=githubsponsors&logoColor=white)](https://github.com/sponsors/mrikirill)

Add **Cloudflare Dynamic DNS (DDNS)** support to **Synology DSM 7 / DSM 6** and **SRM** with **multiple domains, subdomains, wildcards (`*.domain.com`), IDN, and dual-stack IPv4 & IPv6** — using a scoped Cloudflare API Token and zero third-party containers.

!!! tip "Native Kotlin Alternative"
    Looking for a newer native binary alternative? Check out **[KTSynologyDDNSCloudflareMultidomain](https://github.com/mrikirill/KTSynologyDDNSCloudflareMultidomain)** (written in Kotlin).

## Table of Contents

- [Features](#features)
- [Requirements and Limits](#requirements-and-limits)
- [Before You Begin](#before-you-begin)
- [How to Install Cloudflare DDNS on Synology DSM and SRM](#how-to-install-cloudflare-ddns-on-synology-dsm-and-srm)
- [Configure DDNS in DSM or SRM](#configure-ddns-in-dsm-or-srm)
- [Updating and Uninstalling](#updating-and-uninstalling)
- [Debugging and Output Codes](#debugging-and-output-codes)
- [Troubleshooting and Known Issues](#troubleshooting-and-known-issues)
  - [Cloudflare DDNS Missing After a DSM or SRM Update](#cloudflare-ddns-missing-after-a-dsm-or-srm-update)
  - [Connection Test Failed or Error Returned](#connection-test-failed-or-error-returned)
  - [Cloudflare API Error 1038 for Free TLDs](#cloudflare-api-error-1038-for-free-tlds)
- [Development and Contributing](#development-and-contributing)
- [Support This Project](#support-this-project)

## Features

- **Native Synology DDNS Integration**: Registers Cloudflare directly in Synology **DSM** (*Control Panel > External Access > DDNS*) and **SRM** (*Network Center > Internet > QuickConnect & DDNS*).
- **Multidomain, Subdomain, Wildcard & IDN Support**: Update root domains, subdomains, regional TLDs (e.g., `dev.my.domain.com.au`), wildcards (`*.example.com`), and internationalized (IDN / Punycode) domains in a single DDNS entry.
- **Dual-Stack IPv4 & IPv6**: Updates `A` records using Synology's detected external IPv4 address and automatically detects IPv6 via `https://api6.ipify.org` to update matching `AAAA` records.
- **Smart No-Op Skipping**: Compares your current IP against Cloudflare's existing record and skips unnecessary `PATCH` requests when nothing has changed, preserving your TTL and proxy settings.
- **No-SSH Installation**: Install in under a minute using Synology **Task Scheduler** (or via SSH if you prefer).
- **Scoped Cloudflare API v4 Auth**: Uses least-privilege **API Tokens** — never requires your Global API Key.

## Requirements and Limits

| Requirement / Limit | Details |
| :--- | :--- |
| **Supported Systems** | Synology DSM 6 / DSM 7 and Synology SRM |
| **Authentication** | Cloudflare **API Token** (Global API Key is **not** supported) |
| **Pre-existing DNS Records** | Existing `A` (and optional `AAAA`) records must already exist in Cloudflare; this script updates existing records and does not create new ones |
| **Domain Input Limit** | Up to **256 characters** in the DSM/SRM **Username/Email** field (pipe-separated: `\|`) |

## Before You Begin

### 1. Create a Cloudflare API Token

1. Sign in to the [Cloudflare Dashboard](https://dash.cloudflare.com/profile/api-tokens) (or [create a free account](https://dash.cloudflare.com/sign-up)).
2. Go to **My Profile > API Tokens** and click **Create Token** (see [Cloudflare API Tokens docs](https://developers.cloudflare.com/fundamentals/api/get-started/create-token/)).

!!! warning "Use an API Token, not your Global API Key"
    Create a scoped **API Token** — do **not** use your **Global API Key**. Global API Keys will fail authentication (`badauth`).

![Cloudflare API Tokens page showing Create Token button for Synology DDNS](example4.png)

3. Configure the token with these minimum permissions:

   | Scope | Resource | Permission |
   | :--- | :--- | :--- |
   | **Zone** | **Zone** | **Read** |
   | **Zone** | **DNS** | **Edit** |

4. Under **Zone Resources**, choose either:
   - **Include > Specific zone > `<your-domain>`** (recommended least privilege — add one rule per domain you want to update), or
   - **Include > All zones from an account > `<your-account>`** (convenient for many domains).
5. Create the token and copy it somewhere safe — you will paste it into Synology's **Password/Key** field.

### 2. Create DNS Records in Cloudflare

Make sure an `A` record already exists in Cloudflare for every domain or subdomain you want Synology to update (see [Managing DNS records in Cloudflare](https://developers.cloudflare.com/dns/manage-dns-records/how-to/create-dns-records/)). You can put any placeholder IP (such as `192.0.2.1`); the script will overwrite it on the first sync.

- **IPv6 (optional):** If your connection has a public IPv6 address (check at `https://api6.ipify.org`), also create an `AAAA` record for each hostname you want updated over IPv6.
- **Proxy status:** Enabling Cloudflare's orange cloud (**Proxied**) is optional. The script preserves each record's existing **Proxy status** and **TTL**.

![Example Cloudflare DNS A records for Synology DDNS multidomain updates](example1.png)

## How to Install Cloudflare DDNS on Synology DSM and SRM

### Method 1: via Task Scheduler (Recommended, No SSH Required)

1. Open **Control Panel > Task Scheduler**.
2. Click **Create > Scheduled Task > User-defined script**.
3. In the **General** tab:
   - **Task**: `Install Cloudflare DDNS`
   - **User**: `root` **(Important!)**
   - Uncheck **Enabled** (for a one-time run).
4. In the **Task Settings** tab, paste this into **Run command**:
   ```bash
   wget https://raw.githubusercontent.com/mrikirill/SynologyDDNSCloudflareMultidomain/master/install.sh -O /tmp/install.sh && sh /tmp/install.sh
   ```
5. Click **OK** and enter your admin password if prompted.
6. Select the newly created task and click **Run**.
7. Verify success via **Action > View Result**.

!!! tip "Survive DSM updates automatically"
    Instead of deleting the task, you can keep it for 1-click re-runs after DSM updates — or create it as a **Triggered Task > User-defined script** with Event set to **Boot-up** (running as `root`) so Cloudflare DDNS is restored automatically whenever DSM updates and reboots.

### Method 2: via SSH

1. **Enable SSH** on your Synology device (see [Synology KB: Sign in via SSH with root privilege](https://kb.synology.com/en-global/DSM/tutorial/How_to_login_to_DSM_with_root_permission_via_SSH_Telnet)):
   - **DSM:** **Control Panel > Terminal & SNMP > Enable SSH service**
   - **SRM:** **Control Panel > Services > System Services > Terminal > Enable SSH service**

   ![Synology DSM Control Panel Terminal and SNMP Enable SSH service option](example2.png)

2. **Connect via SSH** and run the installer:
   - **For DSM Users** (admin account with `sudo`):
     ```bash
     wget https://raw.githubusercontent.com/mrikirill/SynologyDDNSCloudflareMultidomain/master/install.sh -O /tmp/install.sh && sudo sh /tmp/install.sh
     ```
   - **For SRM Users** (must connect as `root`; uses POSIX `sh`, no `bash` required):
     ```bash
     wget https://raw.githubusercontent.com/mrikirill/SynologyDDNSCloudflareMultidomain/master/install.sh -O /tmp/install.sh && sh /tmp/install.sh
     ```

!!! warning "Disable SSH after setup"
    Disable SSH in Control Panel once installation is complete if you do not need it running.

## Configure DDNS in DSM or SRM

1. Open the DDNS settings page and click **Add**:
   - **DSM:** **Control Panel > External Access > DDNS**
   - **SRM:** **Network Center > Internet > QuickConnect & DDNS > DDNS**
2. Fill in the fields as follows:

   | DSM / SRM Field | Value | Notes |
   | :--- | :--- | :--- |
   | **Service provider** | `Cloudflare` | Added by `install.sh` |
   | **Hostname** | Any non-empty label (e.g., `Cloudflare`) | Ignored by the script; Synology UI requires a value |
   | **Username/Email** | `mydomain.com` or `sub.mydomain.com\|vpn.mydomain.com\|*.mydomain.com` | Pipe-separated (`\|`) list of domains, max **256 characters** |
   | **Password/Key** | Your Cloudflare **API Token** | Scoped token created above (not Global API Key) |

   ![Synology DSM Edit DDNS dialog configured for Cloudflare multidomain](example3.png)

3. Click **Test Connection** — the status should show **Normal** — then click **OK** to save.

!!! tip "Working smoothly?"
    If this saved you time, consider giving the repo a **Star** ⭐ on [GitHub](https://github.com/mrikirill/SynologyDDNSCloudflareMultidomain) or supporting maintenance via [GitHub Sponsors](https://github.com/sponsors/mrikirill)!

## Updating and Uninstalling

- **Updating to the latest release:** Simply re-run the installation command from [Method 1](#method-1-via-task-scheduler-recommended-no-ssh-required) or [Method 2](#method-2-via-ssh). `install.sh` automatically downloads the latest release of `cloudflare.php` and replaces the existing `[Cloudflare]` entry cleanly.
- **Uninstalling:** First remove the Cloudflare entry from DSM/SRM **DDNS** settings, then run via SSH (or a `root` Task Scheduler script):
  ```bash
  sudo rm -f /usr/syno/bin/ddns/cloudflare.php
  sudo sed -i '/^\[Cloudflare\]/,/^\[/ { /^\[Cloudflare\]/d; /^\[/!d; }' /etc.defaults/ddns_provider.conf
  ```

## Debugging and Output Codes

You can invoke `cloudflare.php` directly over SSH to see the exact Synology DDNS response code:

```bash
/usr/bin/php -d open_basedir=/usr/syno/bin/ddns -f /usr/syno/bin/ddns/cloudflare.php "domain1.com|vpn.domain2.com" "your-cloudflare-api-token" "Cloudflare" "1.2.3.4"
```

### Response Code Reference

| Output | Meaning | How to Fix |
| :--- | :--- | :--- |
| `good` | DNS records updated successfully (or IP unchanged). | No action needed. |
| `badauth` | Cloudflare API Token verification failed. | Confirm you entered a scoped **API Token** (not Global API Key) and that it has not expired. |
| `notfqdn` | No valid hostnames were parsed from **Username/Email**. | Check domain spelling, remove spaces, and separate multiple hostnames with `\|`. |
| `nohost` | No matching active Cloudflare zone or existing `A`/`AAAA` record found. | Verify the zone is active, the token grants `Zone:Read` + `DNS:Edit` on that zone, and the `A`/`AAAA` record already exists in Cloudflare. |
| `badparam` | Wrong number of arguments passed to `cloudflare.php`. | Ensure you pass all 4 arguments after the script path when debugging manually. |
| `badagent` | Cloudflare rejected the DNS `PATCH` request. | Check that the token has `Zone > DNS > Edit` permission and that the domain is not a restricted free TLD (error `1038`). |
| `911` | Network or Cloudflare API error while fetching DNS records. | Check your NAS internet access, DNS resolution, and Cloudflare API status. |

## Troubleshooting and Known Issues

### Cloudflare DDNS Missing After a DSM or SRM Update

After major DSM or SRM system updates, Synology resets system directories, which can cause:

- `/usr/syno/bin/ddns/cloudflare.php` to be removed;
- `/etc.defaults/ddns_provider.conf` to reset to Synology's defaults (removing `[Cloudflare]`); and
- Your DDNS panel status to remain stuck on *Loading*.

**Fix:** Re-run the installer from [How to Install](#how-to-install-cloudflare-ddns-on-synology-dsm-and-srm) — or configure the **Boot-up Triggered Task** tip in Method 1 so it heals automatically after future updates.

### Connection Test Failed or Error Returned

This usually shows up as a failed connection test, a `1020` / `badauth` / `nohost` response, or no updates appearing in Cloudflare.

1. Double-check your **API Token** permissions (`Zone:Read`, `DNS:Edit`) and zone scope in [Before You Begin](#before-you-begin).
2. Confirm every domain is in **Username/Email** (pipe-separated `|`, under 256 characters) and that matching `A` / `AAAA` records already exist in Cloudflare.
3. Run the command in [Debugging and Output Codes](#debugging-and-output-codes) to see the exact status code.
4. Check your [Cloudflare Audit Logs](https://developers.cloudflare.com/fundamentals/setup/account/account-security/review-audit-logs/) — successful API updates appear as `Rec set` actions.

### Cloudflare API Error 1038 for Free TLDs

Cloudflare's API blocks programmatic DNS updates for domains using `.cf`, `.ga`, `.gq`, `.ml`, or `.tk` TLDs (see [issue #28](https://github.com/mrikirill/SynologyDDNSCloudflareMultidomain/issues/28) and [Cloudflare Community discussion](https://community.cloudflare.com/t/unable-to-update-ddns-using-api-for-some-tlds/167228/61)):

```json
{
  "result": null,
  "success": false,
  "errors": [
    {
      "code": 1038,
      "message": "You cannot use this API for domains with a .cf, .ga, .gq, .ml, or .tk TLD (top-level domain). To configure the DNS settings for this domain, use the Cloudflare Dashboard."
    }
  ],
  "messages": []
}
```

### Default Cloudflare Proxy Ports

If your DNS records have Cloudflare **Proxied** enabled, only the following ports are proxied by default (source: [Cloudflare Network Ports](https://developers.cloudflare.com/fundamentals/reference/network-ports/)):

| HTTP Ports | HTTPS Ports |
| :--- | :--- |
| `80` | `443` |
| `8080` | `2053` |
| `8880` | `2083` |
| `2052` | `2087` |
| `2082` | `2096` |
| `2086` | `8443` |
| `2095` | |

## Development and Contributing

Run the PHPUnit test suite locally:

```bash
./run_tests.sh
```

- Contributions are welcome — see [CONTRIBUTING.md](https://github.com/mrikirill/SynologyDDNSCloudflareMultidomain/blob/master/CONTRIBUTING.md).
- To report a security issue, please review [SECURITY.md](https://github.com/mrikirill/SynologyDDNSCloudflareMultidomain/blob/master/SECURITY.md).
- Released under the [MIT License](https://github.com/mrikirill/SynologyDDNSCloudflareMultidomain/blob/master/LICENSE).

## Support This Project

This project is free and open-source. If it helped you set up Cloudflare DDNS on your Synology NAS or router, please consider **starring the repository** ⭐ or buying me a coffee/beer via GitHub Sponsors:

[![Sponsor on GitHub](https://img.shields.io/badge/Sponsor%20on%20GitHub-%E2%9D%A4-EA4AAA?style=for-the-badge&logo=githubsponsors&logoColor=white)](https://github.com/sponsors/mrikirill)
