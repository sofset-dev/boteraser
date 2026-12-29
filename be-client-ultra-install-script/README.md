# BE Client ULTRA Install Script (Recommended)

Short description: The BE-Client ULTRA install script turns one dedicated machine into an inline bridge appliance with a single terminal command, filtering bots, scrapers and blacklisted IPs for every server behind it — with nothing installed on the protected servers themselves.

## Disclaimer
DISCLAIMER: This is powerful security software that runs with elevated privileges and modifies your system. It is provided "AS-IS" and "AS-AVAILABLE" without warranty of any kind, express or implied, including but not limited to the warranties of merchantability, fitness for a particular purpose, or non-infringement. Your use of the software is at your own risk. By downloading, installing or using this software, you agree to our [Terms of Service](https://boteraser.com/terms-of-service/) and [Privacy Policy](https://boteraser.com/privacy-policy/).

## Why this
- One-command style setup
- Joins both network cards into a bridge for you (needs NetworkManager)
- Handles common dependencies and system wiring
- Best option if you don't need step-by-step manual control

Manual install alternative: [`../be-client-ultra/README.md`](../be-client-ultra/README.md)

## How it works

The Boteraser ULTRA install script installs the client as an inline bridge appliance that protects every server behind it, without installing anything on those servers. It runs on a dedicated box — a spare computer you already have will do — but that machine must have **two network cards**: one facing the uplink (router or switch), the other facing the servers you protect. The script joins them into a bridge and starts the protection, so all traffic passes through Boteraser ULTRA and unwanted traffic is dropped before it reaches your services.

## Prerequisites
- ARM64 (aarch64) hardware — the ULTRA package is built for ARM64, so the installer stops on other architectures
- A dedicated machine with **two network cards**: one to the uplink (router/switch), one to the protected servers
- Shell access (bash) with sudo/root privileges
- systemd (Debian 12 or 13 recommended)

## Quick start

1. Run the one-line installer:

```bash
curl -fsSL https://github.com/sofset-dev/boteraser/raw/refs/heads/main/be-client-ultra-install-script/be-install-ultra.sh | sudo bash
```

2. The script asks no questions. It will:
- Verify the architecture and root privileges
- Install nftables and `avahi-daemon` if they are missing (Boteraser Finder needs `avahi-daemon` to find the device)
- Download the ULTRA package and verify its signature
- Prepare the bridge `br0` from the two network cards, if there is none
- Remove the older client that used iptables and ipset, if it is installed
- Install and start the services

3. If the script asks for it, restart the device to activate the bridge.

## ULTRA features

| Feature | Description |
|---------|-------------|
| 🌉 Inline Bridge Protection | Filters traffic on the wire, before it reaches your servers |
| 🧬 B1 Fingerprints | Every source crossing the bridge is fingerprinted and matched against the threat lists |
| 🚫 Agentless | Nothing is installed on the protected servers |
| 🖥️ Built-in Web Interface | Blocks with their reason, live traffic, threat lists, allow/deny rules and settings |
| 🌐 Dual-stack Support | IPv4 and IPv6 blocking capabilities |
| ⚡ High-performance Blocking | nftables firewall rules |

## Where ULTRA fits

| Feature | Standard | PRO | ULTRA |
|---------|----------|-----|-------|
| Web traffic protection | ✅ | ✅ | ✅ |
| Server-wide monitoring | ❌ | ✅ | ✅ |
| Installed on the protected server | ✅ | ✅ | ❌ |
| Protects many servers at once | ❌ | ❌ | ✅ |
| Inline (blocks before traffic arrives) | ❌ | ❌ | ✅ |
| Dedicated hardware required | ❌ | ❌ | ✅ |

## Next steps
- Open `http://<device address>/`, sign in with `admin` / `boteraser` and **change the password immediately**
- **Can't find your device?** Use [Boteraser Finder](../boteraser-finder/README.md) for Windows to find it on your network. If your device isn't found, turn on **All devices** to see everything that answers over mDNS.
- On the **API Key** page, enter your API key and the domain that this key has in your account, and accept the terms
- If the network has no DHCP server, the device takes the address `192.168.0.1` after one minute, unless another device uses it. Give your computer an address such as `192.168.0.5` with the mask `255.255.255.0` and open `http://192.168.0.1/`
- Email reports every 12 or 24 hours, through your own mail server: turn them on under **Email Reports**
- The device starts in **Monitor only**. Choose **Block threats** on the **Protection** page to turn on blocking
- Check the status and logs:

```bash
systemctl status boteraser-engine boteraser
journalctl -u boteraser-engine -u boteraser -f
```

- For advanced/fully manual control, see: [`../be-client-ultra/README.md`](../be-client-ultra/README.md)
- To deploy from a ready-made microSD image instead, see: [`../be-client-ultra-install-images/README.md`](../be-client-ultra-install-images/README.md)
