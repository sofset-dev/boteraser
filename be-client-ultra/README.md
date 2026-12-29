# BE Client ULTRA (Manual Inline Bridge Install)

Short description: BE-Client ULTRA turns an ARM64 board with two network cards into a security appliance. It sits between your uplink and the servers or devices you protect, checks all traffic that passes and blocks the addresses on your Boteraser threat lists, so **nothing has to be installed on the protected machines**.

## Disclaimer
DISCLAIMER: This is powerful security software that runs with elevated privileges and modifies your system. It is provided "AS-IS" and "AS-AVAILABLE" without warranty of any kind, express or implied, including but not limited to the warranties of merchantability, fitness for a particular purpose, or non-infringement. Your use of the software is at your own risk. By downloading, installing or using this software, you agree to our [Terms of Service](https://boteraser.com/terms-of-service/) and [Privacy Policy](https://boteraser.com/privacy-policy/).

## When to use
- You want to protect **every server behind one appliance** without touching those servers
- You cannot (or do not want to) install an agent on the protected machines
- You want inline filtering at the network edge, before traffic reaches your services
- You prefer manual installation with full control

## Prerequisites
- ARM64 (aarch64) board with **two network cards**, such as the NanoPi R28S
- Linux with systemd (Debian 12 or 13 recommended)
- Shell access (bash) with sudo/root privileges
- nftables
- `avahi-daemon`, installed before ULTRA, if you want to find the device with [Boteraser Finder](../boteraser-finder/README.md)

## Quick start

### 1. Create the bridge `br0`

Join both network cards in a bridge named `br0` in your network configuration, so it survives a reboot. Verify that both ports are members:

```bash
ls /sys/class/net/br0/brif
```

### 2. Download, extract and install

```bash
cd /opt
wget https://github.com/sofset-dev/boteraser/raw/refs/heads/main/be-client-ultra/be-client-ultra-latest.tar.gz
tar -xzvf be-client-ultra-latest.tar.gz
sudo ./boteraser-ultra/be-client-ultra -setup
```

This installs the program as `/usr/local/bin/boteraser` and starts its services.

### 3. Open the web interface

Open `http://<device address>/` and sign in with `admin` / `boteraser`. **Change the password immediately.**

**Can't find your device?** Use [Boteraser Finder](../boteraser-finder/README.md) for Windows to find it on your network. If your device isn't found, turn on **All devices** to see everything that answers over mDNS.

### 4. Connect your account

On the **API Key** page, enter your ULTRA API key (get it at https://user.boteraser.com/api.php) and the domain that this key has in your account, and accept the terms.

### 5. Turn on blocking

The device starts in **Monitor only**: matches are recorded and nothing is blocked. When the Blocked page shows what you expect, choose **Block threats** on the **Protection** page.

### 6. Check the service status and view logs

```bash
systemctl status boteraser-engine boteraser
journalctl -u boteraser-engine -u boteraser -f
```

## Notes
- BE-Client ULTRA requires an ULTRA subscription
- The ULTRA package is built for ARM64 (aarch64) hardware only
- The lists of your Boteraser account decide what is blocked. They update every 15 minutes
- Supports both IPv4 and IPv6, and uses nftables for high-performance blocking
- If the network has no DHCP server, the device takes the address `192.168.0.1` after one minute, unless another device uses it. Give your computer an address such as `192.168.0.5` with the mask `255.255.255.0` and open `http://192.168.0.1/`
- Email reports every 12 or 24 hours, through your own mail server: turn them on under **Email Reports**
- If the protection stops for any reason, traffic still passes
- The older client that used iptables and ipset cannot update itself. Use the install script: it removes the old client. Enter the API key again

## Other installation options
- Automated one-command install: [`../be-client-ultra-install-script/README.md`](../be-client-ultra-install-script/README.md)
- Ready-to-write ARM appliance image: [`../be-client-ultra-install-images/README.md`](../be-client-ultra-install-images/README.md)
