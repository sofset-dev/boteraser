# Boteraser Finder

A small Windows program that finds your Boteraser ULTRA device on the local network and opens its web interface. You don't need to know the IP address of the device.

## How to use it

1. Download [`BoteraserFinder.zip`](BoteraserFinder.zip) and extract it.
2. Run `BoteraserFinder.exe`. There is nothing to install.
3. Click your Boteraser in the list to open its web interface.

## If no device is found

- Check that Boteraser is powered on.
- Turn on **All devices** to see everything that answers over mDNS. Your device may be listed there under its own name.
- If you installed ULTRA manually, check that `avahi-daemon` was installed on the device before ULTRA.
- Connect the computer to the same network as Boteraser, not to guest Wi-Fi or a VPN.
- Allow Boteraser Finder if Windows Firewall asks.
- Click **Search again**.

On a network that supports mDNS, you can also open `http://boteraser.local` in your browser.

## How it works

Boteraser Finder searches the local network over mDNS (UDP port 5353).
