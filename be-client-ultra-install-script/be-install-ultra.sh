#!/bin/bash
# Installs Boteraser ULTRA on an ARM64 board with two Ethernet ports.
set -euo pipefail

BASE_URL="https://github.com/sofset-dev/boteraser/raw/refs/heads/main/be-client-ultra"
PUBLIC_KEY="qZwlRkm9gp1LIuqJUmBK7mQs2NLV8mzuhnxTJ9sdGH8="
NM_DIR="/etc/NetworkManager/system-connections"

ok()   { echo "✅ $1"; }
info() { echo "ℹ️  $1"; }
die()  { echo "❌ $1" >&2; exit 1; }

# Everything is in functions, so a download that breaks off runs nothing.

check_system() {
    [[ $EUID -eq 0 ]] || die "Run this script as root."
    case "$(uname -m)" in
        aarch64|arm64) ;;
        *) die "Boteraser ULTRA runs on ARM64 boards only (this machine: $(uname -m))." ;;
    esac
    [[ -d /run/systemd/system ]] || die "This system does not use systemd."
}

install_packages() {
    local missing=()
    command -v nft     > /dev/null || missing+=(nftables)
    command -v curl    > /dev/null || missing+=(curl)
    command -v openssl > /dev/null || missing+=(openssl)
    [[ -e /etc/ssl/certs/ca-certificates.crt ]] || missing+=(ca-certificates)
    # Boteraser Finder finds the device through avahi. The protection works without it.
    [[ -d /etc/avahi/services ]] || ! command -v apt-get > /dev/null || missing+=(avahi-daemon)
    [[ ${#missing[@]} -eq 0 ]] && return 0
    command -v apt-get > /dev/null || die "Install these packages first: ${missing[*]}"
    info "Installing: ${missing[*]}"
    apt-get update -qq
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "${missing[@]}" > /dev/null
    ok "Packages installed"
}

ethernet_ports() {
    local p
    for p in /sys/class/net/*; do
        [[ -e "$p/device" && ! -d "$p/wireless" && "$(cat "$p/type")" == 1 ]] && echo "${p##*/}"
    done
    return 0
}

# nmcli can print a warning before the profile.
profile() { sed -n '/^\[/,$p'; }

# Joins both Ethernet ports in the bridge br0. It becomes active with the next
# restart, so an SSH session is not cut off now.
prepare_bridge() {
    if [[ -d /sys/class/net/br0/bridge ]]; then
        [[ $(find /sys/class/net/br0/brif -mindepth 1 | wc -l) -ge 2 ]] || info "The bridge br0 has fewer than two ports. Traffic must pass through it."
        return 0
    fi
    local ports uplink mac port
    mapfile -t ports < <(ethernet_ports)
    if [[ ${#ports[@]} -ne 2 ]] || ! systemctl is-active --quiet NetworkManager; then
        die "Create the bridge br0 from your two Ethernet ports first, then run this script again."
    fi
    uplink="$(ip -4 route show default | sed -n 's/.* dev \([^ ]*\).*/\1/p' | head -1)"
    [[ " ${ports[*]} " == *" $uplink "* ]] || uplink="${ports[0]}"
    mac="$(cat "/sys/class/net/$uplink/address")" # the router keeps giving the same address
    umask 077
    nmcli --offline connection add type bridge con-name br0 ifname br0 \
        connection.autoconnect-priority 100 connection.autoconnect-slaves 1 \
        bridge.forward-delay 4 bridge.max-age 6 ipv4.dhcp-timeout infinity 802-3-ethernet.cloned-mac-address "$mac" | profile > "$NM_DIR/br0.nmconnection"
    for port in "${ports[@]}"; do
        nmcli --offline connection add type ethernet con-name "br0-$port" ifname "$port" \
            connection.autoconnect-priority 100 master br0 slave-type bridge | profile > "$NM_DIR/br0-$port.nmconnection"
    done
    umask 022
    RESTART=1
    ok "Bridge br0 prepared from ${ports[*]}"
}

field() { sed -n "s/^ *\"$1\": \"\(.*\)\",\{0,1\}\$/\1/p" "$TMP/manifest.json"; }

download() {
    info "Downloading Boteraser ULTRA"
    curl -fsSL --retry 2 -o "$TMP/manifest.json" "$BASE_URL/manifest.json" || die "The download failed."
    curl -fsSL --retry 2 -o "$TMP/package.tar.gz" "$BASE_URL/be-client-ultra-latest.tar.gz" || die "The download failed."

    # The signature covers version, address and checksum of the package.
    printf '%s\n%s\n%s' "$(field version)" "$(field url)" "$(field sha256)" > "$TMP/signed"
    field signature | base64 -d > "$TMP/signature"
    { printf '\x30\x2a\x30\x05\x06\x03\x2b\x65\x70\x03\x21\x00'; base64 -d <<< "$PUBLIC_KEY"; } > "$TMP/key"
    openssl pkeyutl -verify -pubin -keyform DER -inkey "$TMP/key" -rawin -in "$TMP/signed" -sigfile "$TMP/signature" > /dev/null 2>&1 \
        || die "The signature is not valid. Nothing was installed."
    echo "$(field sha256)  $TMP/package.tar.gz" | sha256sum -c --quiet > /dev/null 2>&1 \
        || die "The package is damaged. Nothing was installed."
    tar xzf "$TMP/package.tar.gz" -C "$TMP" --no-same-owner
    PROGRAM="$TMP/boteraser-ultra/be-client-ultra"
    [[ "$("$PROGRAM" -version 2> /dev/null)" == "$(field version)" ]] || die "This version does not run here. Nothing was installed."
    ok "Version $(field version) verified"
}

# The old client used iptables and ipset. Its folder with the settings stays.
remove_old_client() {
    [[ -e /etc/systemd/system/be-client-ultra.service ]] || return 0
    systemctl disable --now be-client-ultra > /dev/null 2>&1 || true
    rm -f /etc/systemd/system/be-client-ultra.service /etc/modules-load.d/boteraser-ultra.conf /etc/sysctl.d/99-boteraser-ultra.conf
    local ipt hook
    for ipt in iptables ip6tables; do
        command -v "$ipt" > /dev/null || continue
        for hook in FORWARD INPUT OUTPUT; do
            while "$ipt" -D "$hook" -j BOTERASER-ULTRA 2> /dev/null; do :; done
        done
        "$ipt" -F BOTERASER-ULTRA 2> /dev/null || true
        "$ipt" -X BOTERASER-ULTRA 2> /dev/null || true
    done
    if command -v ipset > /dev/null; then
        ipset destroy boteraser-ultra-v4 2> /dev/null || true
        ipset destroy boteraser-ultra-v6 2> /dev/null || true
    fi
    ok "Old client removed. Its settings are still in its folder"
}

main() {
    echo "BOTERASER ULTRA"
    RESTART=0
    check_system
    install_packages
    TMP="$(mktemp -d /var/tmp/boteraser.XXXXXX)"
    trap 'rm -rf "$TMP"' EXIT
    download
    prepare_bridge
    remove_old_client
    "$PROGRAM" -setup
    ok "Installed"
    echo ""
    [[ $RESTART -eq 1 ]] && info "Restart this device now to activate the bridge: reboot"
    info "Open http://$(hostname -I | cut -d' ' -f1)/ in your browser (the address can change after a restart)."
    info "User name: admin   Password: boteraser   Change the password first."
    info "Then enter your API key on the API Key page. Nothing is blocked until you turn on Block threats on the Protection page."
}

main "$@"
