# BE Client ULTRA Appliance Image (Ready for microSD)

Short description: This folder carries the latest Boteraser ULTRA ARM image. Write it to a microSD card, put the card into ARM hardware with two network cards, and the appliance boots ready to protect the servers behind it.

## Disclaimer
DISCLAIMER: This is powerful security software that runs with elevated privileges and modifies your system. It is provided "AS-IS" and "AS-AVAILABLE" without warranty of any kind, express or implied, including but not limited to the warranties of merchantability, fitness for a particular purpose, or non-infringement. Your use of the software is at your own risk. By downloading, installing or using this software, you agree to our [Terms of Service](https://boteraser.com/terms-of-service/) and [Privacy Policy](https://boteraser.com/privacy-policy/).

## Why this
- No installation at all — the appliance boots configured and ready
- Fastest way to put an inline bridge in front of your servers
- Nothing is installed on the protected servers themselves

## Prerequisites
- ARM hardware with **two network cards**, such as the NanoPi R3S LTS
- A microSD card
- A writer tool: balenaEtcher, Raspberry Pi Imager or `dd`

## Quick start

### 1. Download and write the image

Download the latest Boteraser ULTRA ARM image from https://boteraser.com/be-client-ultra-iinstall-images/ and write it to a microSD card — with balenaEtcher, Raspberry Pi Imager or `dd`.

### 2. Connect the board

The card then goes into ARM hardware that has two network cards: connect one port to your uplink (router or switch) and the other to the servers you protect, then power the board on.

### 3. Open the web interface

The image boots with both ports already joined in a bridge, and the appliance answers on `192.168.0.1`. Open it in a web browser:

```
http://192.168.0.1
```

and sign in with the default credentials:

```
User name: admin
Password: boteraser
```

### 4. Change the password immediately

Change that password right after the first sign-in, under **Account** — the bridge shares one network segment with the uplink and with the servers behind it, so until you do, anything on that segment can sign in.

### 5. Configure the appliance

Then open **Settings** and:

- enter your ULTRA API key (you can get it at: https://user.boteraser.com/api.php)
- list the networks and servers you protect under `PROTECTED_NET` so they are never blocked
- change the bridge address if `192.168.0.1` is already used by a router upstream

The interface shows what is blocked and why, live traffic with its fingerprints, the threat lists, your own allow and deny rules, and the full configuration of the appliance.

✅ That's it! The board now runs Boteraser ULTRA continuously, fingerprinting every source that crosses the bridge and blocking bots, scrapers and blacklisted IPs before they reach the servers you protect.

## Notes
- BE-Client ULTRA requires an ULTRA subscription
- The image is built for ARM64 (aarch64) hardware
- The default address `192.168.0.1` is also the usual address of an ISP router — change it when one sits upstream
- Networks listed in `PROTECTED_NET` are never blocked and never fingerprinted

## Other installation options
- Automated one-command install: [`../be-client-ultra-install-script/README.md`](../be-client-ultra-install-script/README.md)
- Manual install: [`../be-client-ultra/README.md`](../be-client-ultra/README.md)
