# DW WP Monitor

Centralized WordPress management, uptime monitoring, weekly Google PageSpeed Insights tracking, and remote plugin updates for SOGC and client sites.

## Plugins Included

1. **`dw-wp-monitor`** (Hub Plugin) — Install on your central management site (`davewoodbridge.com`).
2. **`dw-wp-monitor-agent`** (Companion Agent) — Lightweight REST agent installed on each monitored SOGC and client WordPress site.

## Automatic WordPress Updates

Both plugins include a built-in GitHub Releases updater pointing to `davewoodbridge/dw-wp-monitor`.

When a new GitHub Release is published with `dw-wp-monitor.zip` and `dw-wp-monitor-agent.zip` attached:
- WordPress automatically detects the new version on **Plugins → Installed Plugins** and **Dashboard → Updates**.
- **DW WP Monitor** on your hub will also detect updates for **DW WP Monitor Agent** across your managed sites so you can update the agent remotely in one click.

## How to Publish a New Version

1. Bump the `Version:` header and version constant (`DW_WPM_VERSION` / `DW_WPM_AGENT_VERSION`) in:
   - `dw-wp-monitor/dw-wp-monitor.php`
   - `dw-wp-monitor-agent/dw-wp-monitor-agent.php`
2. Commit your changes and push a matching version tag:
   ```bash
   git add .
   git commit -m "Release v1.0.1"
   git tag v1.0.1
   git push origin main --tags
   ```
3. GitHub Actions (`.github/workflows/release.yml`) automatically packages `dw-wp-monitor.zip` and `dw-wp-monitor-agent.zip` and attaches them to the new GitHub Release.
