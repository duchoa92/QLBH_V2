#!/usr/bin/env bash
# Tắt màn hình máy chủ Ubuntu (không tắt máy). Chạy bằng root qua dịch vụ systemd qlbh-screen-off,
# do website khởi động từ nút "Tắt màn hình máy chủ". Màn hình tự sáng lại khi chạm chuột/bàn phím.
# Thử lần lượt: phiên đồ họa X11, phiên Wayland (GNOME), rồi màn hình console.
set -u
LOG=/var/lib/qlbh/screen-off.log
ok=0
log() { printf '%s %s\n' "$(date '+%F %T')" "$*" >> "$LOG" 2>/dev/null || true; }

# 1) Phiên đồ họa đang hoạt động
if command -v loginctl >/dev/null 2>&1; then
    while read -r sid _; do
        [[ -n ${sid:-} ]] || continue
        props="$(loginctl show-session "$sid" -p Type -p Name -p Uid -p Display -p Active 2>/dev/null)" || continue
        prop() { sed -n "s/^$1=//p" <<<"$props"; }
        [[ "$(prop Active)" == yes ]] || continue
        type="$(prop Type)"; user="$(prop Name)"; uid="$(prop Uid)"; display="$(prop Display)"
        case "$type" in
            x11)
                home="$(getent passwd "$user" | cut -d: -f6)"
                for xa in "/run/user/$uid/gdm/Xauthority" "$home/.Xauthority"; do
                    [[ -r $xa ]] || continue
                    if runuser -u "$user" -- env DISPLAY="${display:-:0}" XAUTHORITY="$xa" xset dpms force off >/dev/null 2>&1; then ok=1; break; fi
                done
                ;;
            wayland)
                if runuser -u "$user" -- env DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/$uid/bus" \
                    gdbus call --session --dest org.gnome.Mutter.DisplayConfig --object-path /org/gnome/Mutter/DisplayConfig \
                    --method org.freedesktop.DBus.Properties.Set org.gnome.Mutter.DisplayConfig PowerSaveMode '<int32 1>' >/dev/null 2>&1; then
                    ok=1
                fi
                ;;
        esac
    done < <(loginctl list-sessions --no-legend 2>/dev/null)
fi

# 2) Màn hình console (máy chạy bản server, không có giao diện đồ họa)
if [[ $ok -eq 0 ]]; then
    if command -v setterm >/dev/null 2>&1 && [[ -w /dev/tty1 ]]; then
        TERM=linux setterm --blank force </dev/tty1 >/dev/tty1 2>/dev/null && ok=1
    fi
    if [[ -w /sys/class/graphics/fb0/blank ]]; then
        echo 1 > /sys/class/graphics/fb0/blank 2>/dev/null && ok=1
    fi
fi

if [[ $ok -eq 1 ]]; then log "đã tắt màn hình"; exit 0; fi
log "không tắt được màn hình (không thấy phiên đồ họa hỗ trợ hoặc thiếu xset/gdbus/setterm)"
exit 1
