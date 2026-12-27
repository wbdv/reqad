#!/bin/bash

VERSION='0.2.2 - Dec 22, 2026'

# Merged from install-el8.sh (0.0.27) + install-el9.sh (0.0.30). One script for
# every Enterprise Linux release; EL-specific bits are switched on ${EL} below.
EL=$(rpm -E %rhel 2>/dev/null)

# Overridable from the environment so the meta-installer can inject them.
SSH_KEY="${SSH_KEY:-}"
MM_LICENSE_KEY="${MM_LICENSE_KEY:-}"
EMAIL="${EMAIL:-}"

WHITE='\033[1;37m'
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[0;33m'
BLUE='\033[0;33m'
NC='\033[0m' # No Color

echo -ne "${YELLOW}"
echo -e "┌──────────────────────────────────────────────────────────────────────────────┐"
echo "│ Reqad install script version ${VERSION}                            │"
echo -e "└──────────────────────────────────────────────────────────────────────────────┘\n"
echo -ne "${NC}"

if [ "$EUID" -ne 0 ]
    then echo "Please run as root"  1>&2
    exit 1
fi

if [ "$SSH_PORT" == "" ]
    then SSH_PORT="22"
fi

if [ "$TIMEZONE" == "" ]
    then TIMEZONE='UTC'
fi

if [ "$PHP_VERSION" == "" ]
    then PHP_VERSION='8.3'
fi
export PHP_VERSION

# Email stack (exim/dovecot) is opt-in: WITH_EMAIL=true|yes|1
case "$(echo "${WITH_EMAIL}" | tr '[:upper:]' '[:lower:]')" in
    1|true|yes|y|on) WITH_EMAIL=1 ;;
    *) WITH_EMAIL=0 ;;
esac

# WordPress Toolkit and the app installer are on unless left out:
# WITH_WPTOOLKIT / WITH_APP_INSTALLER = false|no|0 (unset = on). Only their
# switches in server-software.ini; wp-cli comes with the reqad rpm either way.
yes_unless_no() {
    case "$(echo "$1" | tr '[:upper:]' '[:lower:]')" in
        0|false|no|n|off) echo 0 ;;
        *) echo 1 ;;
    esac
}
WITH_WPTOOLKIT=$(yes_unless_no "${WITH_WPTOOLKIT}")
WITH_APP_INSTALLER=$(yes_unless_no "${WITH_APP_INSTALLER}")

IP=`ip address show | grep 'scope global' | grep 'inet ' | head -n 1 | awk {'print $2'} | awk -F/ {'print $1'}`
HOSTNAME=`hostnamectl status | grep 'Static hostname:' | awk {'print $3'}`
# No static hostname: EL9 prints "(unset)", EL8 leaves the line out
case "${HOSTNAME}" in ''|'(unset)') HOSTNAME=$(hostname) ;; esac
# The name reverse DNS gives this server's addresses (empty when there is none)
REVERSE=$(hostname -A | awk {'print $1'})
ARCH=`hostnamectl status | grep 'Architecture:' | awk {'print $2'}`
OS=`cat /etc/os-release | grep 'PRETTY_NAME=' | awk -F\" {'print $2'}`
MEMORY=`free -hmw --si | grep 'Mem:' | awk {'print $2'}`
CPU=`lscpu | grep -e '^Model name' | awk -F\: {'print $2'} | awk '{$1=$1};1'`
VCORE=`lscpu | grep -e '^CPU(s):' | awk -F\: '{print $2}' | awk '{$1=$1};1'`
DISKSPACE=`lsblk | grep 'disk' | awk {'print $4'}`
#SESTATUS=`sestatus | awk {'print $3'}`
SESTATUS=$(grep -E '^SELINUX=' /etc/selinux/config | awk -F= {'print $2'})

echo "        IP Address: ${IP}"
echo "       Reverse DNS: ${REVERSE:-none}"
hostnamectl status | grep -E --color=none 'Static hostname|Operating System|Kernel|Architecture|Virtualization' | sed 's/^/  /'
echo "         Processor: ${CPU}"
echo "            vCores: ${VCORE}"
echo "            Memory: ${MEMORY}"
echo "        Disk Space: ${DISKSPACE}"

if [[ "${ARCH}" != "x86-64" ]]
    then echo -e "\n ${RED}ERROR: Detected architecture ${ARCH}. Only x86-64 architecture is supported.${NC}\n"  1>&2
    exit 1
fi

case "${EL}" in
    8|9) ;;
    *)  echo -e "\n ${RED}ERROR: Detected operating system: ${OS}. Only Enterprise Linux 8 and 9 (Rocky, AlmaLinux, RHEL, Oracle, CentOS Stream) are supported.${NC}\n" 1>&2
        exit 1 ;;
esac

#==[ hostname ]===============================================
# The reqad package refuses to install when the hostname does not resolve (its
# %pre asks DNS with `host`, which skips /etc/hosts), and the panel's certificate
# is made for that name. So check it here, before anything is installed.
# hostname_error NAME -> prints why NAME can't be used, nothing when it can.
hostname_error() {
    local name="$1" out
    case "${name}" in
        '') echo "no hostname is set"; return ;;
        localhost|localhost.*|*.localdomain|*.local)
            echo "'${name}' is a local-only name"; return ;;
        *.*) ;;
        *)  echo "'${name}' is not a full name (like server.example.com)"; return ;;
    esac
    command -v host >/dev/null 2>&1 || return 0
    out=$(host "${name}" 2>&1 | grep -E 'has (IPv6 )?address')
    if [ -z "${out}" ]; then
        echo "'${name}' does not resolve in DNS"; return
    fi
    if ! echo "${out}" | grep -qvE 'address (127\.|::1$)'; then
        echo "'${name}' resolves only to a loopback address"
    fi
}

# hostname_generic NAME -> true when NAME looks like a provider's default name:
# this server's IPv4 address in it (94-237-95-217.de-fra1.upcloud.host,
# static.217.95.237.94.clients.your-server.de), or a domain providers give out.
hostname_generic() {
    local name="${1,,}" a b c d
    name="${name%.}"
    [ -n "${name}" ] || return 1
    if [ -n "${IP}" ]; then
        IFS=. read -r a b c d <<< "${IP}"
        case "${name}" in
            *"${a}-${b}-${c}-${d}"*|*"${d}-${c}-${b}-${a}"*|*"${a}.${b}.${c}.${d}"*|*"${d}.${c}.${b}.${a}"*) return 0 ;;
        esac
    fi
    case "${name}" in
        *.upcloud.host|*.your-server.de|*.vultrusercontent.com|*.contaboserver.net|*.linodeusercontent.com|\
        *.compute.amazonaws.com|*.compute.internal|*.googleusercontent.com|*.cloudapp.azure.com|*.vps.ovh.net|\
        *.hostwindsdns.com) return 0 ;;
    esac
    return 1
}

# Skipped when Reqad is already installed (a re-run): the name passed then.
if ! rpm -q --quiet reqad; then
    # host comes with bind-utils, not always on a minimal install
    if ! command -v host >/dev/null 2>&1; then
        (dnf -y install bind-utils) >> ./install_reqad.log 2>&1
    fi

    HOST_ERR=$(hostname_error "${HOSTNAME}")
    # A bad hostname is swapped for the reverse DNS name, but only one that passes
    # the same check (an empty or "localhost" answer would leave it worse) and is
    # not the provider's default name: mail from such a name looks like a home
    # connection to spam filters, the admin cannot add DNS records for it, and
    # every customer of the provider shares Let's Encrypt's weekly limit for its
    # domain. The admin then picks a name of their own (or sets that one
    # deliberately: an explicit hostname is only warned about below).
    if [ -n "${HOST_ERR}" ] && [ -n "${REVERSE}" ] && [ "${REVERSE}" != "${HOSTNAME}" ] \
       && [ -z "$(hostname_error "${REVERSE}")" ]; then
        if hostname_generic "${REVERSE}"; then
            echo -e "\n ${RED}ERROR: hostname: ${HOST_ERR}.${NC}" 1>&2
            echo -e " The only other name this server has is ${REVERSE}, the default reverse" 1>&2
            echo -e " DNS name of your provider. Mail sent from a name like that is often marked as" 1>&2
            echo -e " spam, and you cannot add DNS records for it. Use a name of a domain you control:\n" 1>&2
            echo -e "     1. In your DNS, point server.example.com (an A record) to ${IP:-the IP of this server}" 1>&2
            echo -e "     2. hostnamectl set-hostname server.example.com" 1>&2
            echo -e "     3. In your provider's control panel, set the reverse DNS of ${IP:-the IP} to" 1>&2
            echo -e "        server.example.com\n" 1>&2
            echo -e " Then run the installer again.\n" 1>&2
            exit 1
        fi
        echo -e "\n ${YELLOW}SET: hostname to ${REVERSE} instead of ${HOSTNAME}${NC}" 1>&2
        (hostnamectl set-hostname "${REVERSE}") >> ./install_reqad.log 2>&1
        HOSTNAME="${REVERSE}"
        HOST_ERR=''
    fi

    if [ -n "${HOST_ERR}" ]; then
        echo -e "\n ${RED}ERROR: hostname: ${HOST_ERR}.${NC}" 1>&2
        echo -e " Reqad needs a fully qualified hostname with a DNS A record pointing to this" 1>&2
        echo -e " server (it is also used for the panel's SSL certificate). Set it and run the" 1>&2
        echo -e " installer again:\n" 1>&2
        echo -e "     hostnamectl set-hostname server.example.com" 1>&2
        echo -e "     host server.example.com     # must show this server's IP address\n" 1>&2
        exit 1
    fi

    # Behind NAT the name rightly points to a public address this server doesn't
    # see, so this is only a warning (the certificate for the name may fail).
    if command -v host >/dev/null 2>&1 && [ -n "${IP}" ] \
       && ! host "${HOSTNAME}" 2>/dev/null | awk -v ip="${IP}" '$NF == ip {f = 1} END {exit !f}'; then
        echo -e "\n ${YELLOW}NOTE: ${HOSTNAME} does not point to ${IP} - fine behind NAT, but the" 1>&2
        echo -e " Let's Encrypt certificate for it will only work once it points to this server.${NC}" 1>&2
    fi

    # The admin set the provider's default name on purpose: allowed, said loudly.
    if hostname_generic "${HOSTNAME}"; then
        echo -e "\n ${YELLOW}WARNING: ${HOSTNAME} looks like your provider's default name." 1>&2
        echo -e " Mail sent from it is often marked as spam, you cannot add DNS records for it," 1>&2
        echo -e " and its Let's Encrypt certificate may be refused (all the provider's customers" 1>&2
        echo -e " share one weekly limit). A name of a domain you control is better: stop now" 1>&2
        echo -e " (Ctrl+C) to change it, or the install goes on in 15 seconds.${NC}" 1>&2
        sleep 15
    fi
fi

# Reverse DNS: other mail servers compare the name the IP's reverse DNS gives with
# the name this server greets them with. Only a note - many providers set it in
# their control panel, and it can be done after the install.
# Asked in DNS (hostname -A may answer from /etc/hosts); a private address
# (behind NAT) has no reverse DNS of its own to set.
REV_NOW=''
command -v host >/dev/null 2>&1 && REV_NOW=$(host "${IP}" 2>/dev/null | awk '/domain name pointer/ {print $NF; exit}')
REV_NOW="${REV_NOW%.}"
case "${IP}" in ''|10.*|192.168.*|172.1[6-9].*|172.2[0-9].*|172.3[01].*|100.6[4-9].*|100.[7-9][0-9].*|100.1[01][0-9].*|100.12[0-7].*) ;;
*)  if [ "${REV_NOW,,}" != "${HOSTNAME,,}" ]; then
    echo -e "\n ${YELLOW}NOTE: the reverse DNS of ${IP} is ${REV_NOW:-not set}, not ${HOSTNAME}." 1>&2
    echo -e " Set it to ${HOSTNAME} in your provider's control panel (it can be done after" 1>&2
    echo -e " the install), or mail from this server may be marked as spam.${NC}" 1>&2
    fi ;;
esac

echo -e "${GREEN}"
echo -e "┌──────────────────────────────────────────────────────────────────────────────┐"
echo -e "│ All ok, proceed to installation.                                             │"
echo -e "└──────────────────────────────────────────────────────────────────────────────┘\n"
echo -ne "${NC}"

VIRT=$(systemd-detect-virt 2>/dev/null || echo none)

if [ "$1" == "--skip-update" ]; then
    echo -e "  ~~~ skip dnf update and packages install ~~~\n";
else
	# linux-firmware is ~1.5 GB of driver blobs for physical hardware (wifi, GPU,
	# exotic NICs). A guest (KVM, Xen, VMware, LXC, ...) never loads any of it, so
	# exclude it from dnf on a VPS: it is the single slowest part of the first update.
	#
	# On KVM we go further and replace it with reqad-firmware-stub once the reqad
	# repo is set up (see "firmware" below). Only while it is installed: EL8's
	# kernel-core carries "Requires(pre): linux-firmware", so with the package gone
	# and excluded dnf refuses to install any kernel ("nothing provides
	# linux-firmware needed by kernel-core"). The installed copy keeps that
	# dependency satisfied during this update, and nothing is re-downloaded.
	if [ "${VIRT}" != "none" ] && rpm -q --quiet linux-firmware \
	   && ! grep -q '^exclude=.*linux-firmware' /etc/dnf/dnf.conf; then
	    printf '%-35.35s ' "Exclude linux-firmware (${VIRT} VM)"
	    if grep -q '^exclude=' /etc/dnf/dnf.conf; then
	        sed -i 's/^exclude=.*/&,linux-firmware/' /etc/dnf/dnf.conf
	    else
	        echo "exclude=linux-firmware" >> /etc/dnf/dnf.conf
	    fi
	    echo -e "[ ${GREEN}DONE${NC} ]"
	fi

    echo -n "Updating linux rpm                  ";
	(dnf clean all) >> ./install_reqad.log 2>&1
	(dnf --refresh makecache && dnf -y update) >> ./install_reqad.log 2>&1
	echo -e "[ ${GREEN}DONE${NC} ]"
	if [ ! -f "/etc/yum.repos.d/epel.repo" ]; then
	    echo -n "Install epel                        ";
	    (dnf install -y epel-release) >> ./install_reqad.log 2>&1
	    echo -e "[ ${GREEN}DONE${NC} ]"
	fi

	# Union of the old el8 and el9 lists. iptables is the only real EL difference:
	# EL8 ships the legacy iptables package, EL9 replaced it with iptables-nft.
	PKGS="bash-completion bind-utils binutils bzip2 cloud-init cloud-utils-growpart"
	PKGS="${PKGS} cronie curl dialog dnf-utils e2fsprogs expect git htop iptables-libs"
	PKGS="${PKGS} mlocate net-tools pigz policycoreutils-python-utils pv rsyslog screen"
	PKGS="${PKGS} sqlite systemd-timesyncd sysstat tar tmpwatch unzip vim-enhanced vnstat wget"
	if [ "${EL}" -ge 9 ]; then
	    PKGS="${PKGS} iptables-nft"
	else
	    PKGS="${PKGS} iptables"
	fi

	# Ask rpm per package rather than counting matches against a magic threshold -
	# the old `rpm -qa | grep -E ... | wc -l` -lt 30/34 test silently skipped the
	# whole install whenever the count drifted.
	MISSING=""
	for PKG in ${PKGS}; do
	    rpm -q --quiet "${PKG}" || MISSING="${MISSING} ${PKG}"
	done
	if [ -n "${MISSING}" ]; then
	    echo -n "Install the missing packages        ";
	    (dnf install -y ${MISSING}) >> ./install_reqad.log 2>&1
	    echo -e "[ ${GREEN}DONE${NC} ]"
	fi
fi

# geolite2-country / geolite2-city are the distro's GeoLite2 copies, frozen at
# December 2019 (MaxMind no longer lets distributions ship newer ones). Nothing
# needs them: ipcalc and php-maxminddb only recommend them. Reqad keeps its own
# DB-IP Lite copy up to date (/var/lib/reqad/geoip, also for nginx's geoip2
# module), so take them out and keep dnf from pulling them back in.
if ! grep -q '^exclude=.*geolite2' /etc/dnf/dnf.conf; then
    if grep -q '^exclude=' /etc/dnf/dnf.conf; then
        sed -i 's/^exclude=.*/&,geolite2-*/' /etc/dnf/dnf.conf
    else
        echo "exclude=geolite2-*" >> /etc/dnf/dnf.conf
    fi
fi
if rpm -q --quiet geolite2-country || rpm -q --quiet geolite2-city; then
    echo -n "Remove the outdated GeoLite2 files  ";
    (dnf -y remove geolite2-country geolite2-city) >> ./install_reqad.log 2>&1
    echo -e "[ ${GREEN}DONE${NC} ]"
fi

if [ ! -f "/root/.vimrc" ]; then
    echo "
alias vi='vim'
PS1='\[\033[01;31m\]\u\[\033[01;90m\].\[\033[01;32m\]\h \[\033[01;96m\]\w \[\033[01;90m\]\\\$ \[\033[00m\]'
" >> /root/.bashrc

    alias vi='vim'
	PS1='\[\033[01;31m\]\u\[\033[01;90m\].\[\033[01;32m\]\h \[\033[01;96m\]\w \[\033[01;90m\]\\\$ \[\033[00m\]'

    # vim80 on EL8, vim82 on EL9, vim91 on EL10 - resolve it instead of guessing
    VIMSYNTAX=$(ls -d /usr/share/vim/vim*/syntax 2>/dev/null | tail -n 1)
    if [ -d "${VIMSYNTAX}" ]; then
        (wget -q https://www.vim.org/scripts/download_script.php?src_id=19394 -O ${VIMSYNTAX}/nginx.vim) >> ./install_reqad.log 2>&1
        (wget -q https://raw.githubusercontent.com/tmatilai/vim-monit/master/syntax/monitrc.vim -O ${VIMSYNTAX}/monit.vim) >> ./install_reqad.log 2>&1
    fi
    echo 'syntax on
autocmd BufRead,BufNewFile /etc/php-fpm.conf set syntax=dosini
autocmd BufRead,BufNewFile /etc/php-fpm.d/*.conf set syntax=dosini
autocmd BufRead,BufNewFile /etc/nginx/*,/etc/nginx/conf.d/*,/usr/local/nginx/conf/*,*/conf/nginx.conf set syntax=nginx
autocmd BufRead,BufNewFile /etc/monit.d/*,/etc/monitrc set syntax=monit
set background=light
highlight Comment ctermfg=darkgrey
filetype plugin indent on
set tabstop=4
" when indenting with '\>', use 4 spaces width
set shiftwidth=4
" On pressing tab, insert 4 spaces
set expandtab
set paste
' > /root/.vimrc
fi

#=[ disable selinux ]=================================================================================================
if [[ "${SESTATUS}" != "disabled" ]]; then
    echo -n "Disable SELINUX                     "
    sed -i 's/SELINUX=enforcing/SELINUX=disabled/' /etc/selinux/config
    sed -i 's/SELINUX=permissive/SELINUX=disabled/' /etc/selinux/config
    setenforce 0
    echo -e "[ ${GREEN}DONE${NC} ]"
fi

#=[ qemu & fstrim ]===================================================================================================
# The guest agent only where the hypervisor gives it its channel: without the
# virtio port its unit waits for a device that never comes (UpCloud, many VPS).
if [ -e /dev/virtio-ports/org.qemu.guest_agent.0 ]; then
    (dnf install -y qemu-guest-agent && systemctl enable --now qemu-guest-agent) >> ./install_reqad.log  2>&1
fi
(systemctl enable --now fstrim.timer) >> ./install_reqad.log  2>&1

#=[ sysstat & vnstat ]===================================================================================================
    (systemctl enable --now sysstat.service sysstat-collect.timer sysstat-summary.timer vnstat.service) >> ./install_reqad.log  2>&1

#=[ ssh ]=============================================================================================================
(dnf install -y openssh-server) >> ./install_reqad.log 2>&1
# Absolute paths: the installer runs from its own folder (/var/tmp/reqad-install)
install -d -m 0700 /root/.ssh
if [ -n "${SSH_KEY}" ] && ! grep -qxF "${SSH_KEY}" /root/.ssh/authorized_keys 2>/dev/null; then
    echo "${SSH_KEY}" >> /root/.ssh/authorized_keys
fi
[ -f /root/.ssh/authorized_keys ] && chmod 0600 /root/.ssh/authorized_keys

if [ ! -f "/root/.ssh/id_rsa" ]; then
    (ssh-keygen -f /root/.ssh/id_rsa -N "") >> ./install_reqad.log 2>&1
fi

(mkdir -p /var/log/sssd/) >> ./install_reqad.log 2>&1
sed -i 's/#Port 22/Port '"${SSH_PORT}"'/' /etc/ssh/sshd_config
sed -i 's/#ListenAddress 0.0.0.0/ListenAddress 0.0.0.0/' /etc/ssh/sshd_config
sed -i 's/#UseDNS no/UseDNS no/' /etc/ssh/sshd_config
sed -i 's/#UseDNS yes/UseDNS no/' /etc/ssh/sshd_config

# Password logins go off only when root can still get in with a key: with no
# key in authorized_keys (none given, none there before) that would lock root
# out of SSH. ssh-keygen -l fails on a file with no valid key in it.
if ssh-keygen -l -f /root/.ssh/authorized_keys >/dev/null 2>&1; then
    sed -i 's/#PermitRootLogin yes/PermitRootLogin prohibit-password/' /etc/ssh/sshd_config
    sed -i 's/#PermitRootLogin prohibit-password/PermitRootLogin prohibit-password/' /etc/ssh/sshd_config
    sed -i 's/PasswordAuthentication yes/PasswordAuthentication no/' /etc/ssh/sshd_config
    sed -i 's/#PasswordAuthentication yes/PasswordAuthentication no/' /etc/ssh/sshd_config
    sed -i 's/#PasswordAuthentication no/PasswordAuthentication no/' /etc/ssh/sshd_config
    SSH_KEYS=1
else
    SSH_KEYS=0
fi

(systemctl enable sshd) >> ./install_reqad.log 2>&1
(systemctl restart sshd) >> ./install_reqad.log 2>&1

# Say what sshd really does: files in /etc/ssh/sshd_config.d/ (cloud-init, the
# OS installer's root login choice) are read first and win over sshd_config.
SSH_PW=$(sshd -T 2>/dev/null | awk '$1 == "passwordauthentication" {print $2}')
if [ "${SSH_KEYS}" == "1" ]; then
    echo "Note: SSH port ${SSH_PORT}, password authentication: ${SSH_PW:-unknown}."
else
    echo -e "${YELLOW}Note: SSH port ${SSH_PORT}. root has no SSH key in /root/.ssh/authorized_keys, so"
    echo -e "      password authentication was left as it was (${SSH_PW:-unknown}). Add a key, then set"
    echo -e "      PasswordAuthentication no in /etc/ssh/sshd_config.${NC}"
fi

#=[ disable ipv6 ]====================================================================================================
#echo "net.ipv6.conf.all.disable_ipv6 = 1
#net.ipv6.conf.default.disable_ipv6 = 1" >> /etc/sysctl.conf
#sysctl -p

#=[ csf ]=============================================================================================================
if [ ! -d "/etc/csf/" ]; then
echo -n "Install Configserver Firewall (csf) "
# File::Copy and File::Find have no standalone RPM in EL8's default perl:5.26
# module stream (they come with perl-interpreter); asking for them there fails
# with "All matches were filtered out by modular filtering". EL9 ships them as
# real packages.
CSF_PERL="ipset perl perl-libwww-perl perl-Net-SSLeay perl-IO-Socket-SSL perl-LWP-Protocol-https perl-GDGraph perl-Math-BigInt perl-Math-BigInt-FastCalc perl-Crypt-SSLeay"
if [ "${EL}" -ge 9 ]; then
    CSF_PERL="${CSF_PERL} perl-File-Copy perl-File-Find"
fi
# One unresolvable name (perl-GDGraph and perl-Crypt-SSLeay live in EPEL, which
# may not be there yet) aborts the whole dnf transaction and leaves NOTHING
# installed - that is how csf ended up missing Math::BigInt on EL8. Install the
# dependencies one at a time so a missing optional one cannot take the rest down.
for CSF_PKG in ${CSF_PERL}; do
    rpm -q --quiet "${CSF_PKG}" && continue
    (dnf -y install "${CSF_PKG}") >> ./install_reqad.log 2>&1
done
# csf's own perl scripts hard-require Math::BigInt; nothing else on a minimal
# install pulls it in, so fail loudly here instead of inside csftest.pl.
if ! perl -MMath::BigInt -e1 >/dev/null 2>&1; then
    (dnf -y install perl-Math-BigInt) >> ./install_reqad.log 2>&1
    perl -MMath::BigInt -e1 >/dev/null 2>&1 || \
        echo -e "\n${RED}WARNING${NC}: perl module Math::BigInt is missing - csf may not work." 1>&2
fi
(wget -q https://repo.reqad.net/csf.tgz) >> ./install_reqad.log 2>&1
(tar xzf csf.tgz) >> ./install_reqad.log 2>&1
cd csf
(./csftest.pl) >> ../install_reqad.log 2>&1
(./install.sh) >> ../install_reqad.log 2>&1
sed -i 's/TESTING = "1"/TESTING = "0"/' /etc/csf/csf.conf
sed -i 's/PT_LIMIT = "60"/PT_LIMIT = "0"/' /etc/csf/csf.conf
sed -i 's/PT_USERMEM = "512"/PT_USERMEM = "0"/' /etc/csf/csf.conf
sed -i 's/PT_USERTIME = "1800"/PT_USERTIME = "0"/' /etc/csf/csf.conf
sed -i 's/RESTRICT_SYSLOG = "0"/RESTRICT_SYSLOG = "3"/' /etc/csf/csf.conf
sed -i 's/SMTPAUTH_LOG = "\/var\/log\/secure"/SMTPAUTH_LOG = "\/var\/log\/exim\/main.log"/' /etc/csf/csf.conf
sed -i 's/CUSTOM1_LOG = "\/var\/log\/customlog"/CUSTOM1_LOG = "\/var\/log\/exim\/reject.log"/' /etc/csf/csf.conf
sed -i 's/LF_PERMBLOCK_ALERT = "1"/LF_PERMBLOCK_ALERT = "0"/' /etc/csf/csf.conf
sed -i 's/LF_NETBLOCK_ALERT = "1"/LF_NETBLOCK_ALERT = "0"/' /etc/csf/csf.conf
sed -i 's/LF_EMAIL_ALERT = "1"/LF_EMAIL_ALERT = "0"/' /etc/csf/csf.conf
sed -i 's/LF_TEMP_EMAIL_ALERT = "1"/LF_TEMP_EMAIL_ALERT = "0"/' /etc/csf/csf.conf
sed -i 's/DROP_LOGGING = "1"/DROP_LOGGING = "0"/' /etc/csf/csf.conf
sed -i 's/AUTO_UPDATES = "1"/AUTO_UPDATES = "0"/' /etc/csf/csf.conf
sed -i 's/LF_IPSET = "0"/LF_IPSET = "1"/' /etc/csf/csf.conf

# add 465 port to TCP_OUT
if grep "TCP_OUT" /etc/csf/csf.conf | grep -qv ",465,"; then
    sed -i 's/,587,/,465,587,/' /etc/csf/csf.conf
fi

if [[ "${MM_LICENSE_KEY}" != "" ]]; then
	sed -i 's/MM_LICENSE_KEY = ""/MM_LICENSE_KEY = "'${MM_LICENSE_KEY}'"/' /etc/csf/csf.conf
	sed -i 's/CC_SRC = "2"/CC_SRC = "1"/' /etc/csf/csf.conf
fi

#sed -i 's/CC_DENY = ""/CC_DENY = "XX"/' /etc/csf/csf.conf
#sed -i 's/CC_IGNORE = ""/CC_IGNORE = "XX"/' /etc/csf/csf.conf

cd ..
rm -rf csf*


echo "exe:/usr/sbin/nginx
exe:/usr/sbin/httpd
exe:/usr/sbin/mysqld
exe:/usr/sbin/mariadbd
exe:/usr/libexec/mysqld
exe:/usr/bin/redis-server
exe:/usr/sbin/exim
exe:/usr/sbin/php-fpm
exe:/usr/sbin/varnishd
exe:/usr/libexec/dovecot/imap-login
exe:/usr/libexec/dovecot/pop3-login
exe:/usr/share/elasticsearch/jdk/bin/java
" >> /etc/csf/csf.pignore

echo "Include /etc/csf/cpanel.cloudflare.ignore
35.173.69.86	#freshping.io
18.179.133.14	#freshping.io
34.246.131.0	#freshping.io
13.251.205.206	#freshping.io
52.60.140.174	#freshping.io
13.55.57.184	#freshping.io
52.42.49.200	#freshping.io
13.232.175.73	#freshping.io
18.228.60.182 	#freshping.io
18.130.156.195	#freshping.io
" >> /etc/csf/csf.ignore

wget -q -O /etc/csf/cpanel.cloudflare.ignore https://www.cloudflare.com/ips-v4

# add port 2087 to csf TCP_IN
tcpinports=(`egrep '^TCP_IN =' /etc/csf/csf.conf | awk -F= {'print $2'} | sed 's/[ "]//g' | sed 's/,/ /g'`)
if [[ ! " ${tcpinports[*]} " =~ 2087 ]]; then
    sed -i 's/^TCP_IN = "\(.*\)"/TCP_IN = "\1,2087"/' /etc/csf/csf.conf
fi

(csf -ra) >> ./install_reqad.log 2>&1
echo -e "[ ${GREEN}DONE${NC} ]"
fi

#==[ timezone ]==============================================
LOCALTIMEZONE=$(timedatectl show --property="Timezone" | awk -F= {'print $2'})
if [[ "${TIMEZONE}" != "${LOCALTIMEZONE}" ]]; then
    printf '%-35.35s ' "Timezone ${TIMEZONE}"
	timedatectl set-timezone ${TIMEZONE} 
	localectl set-locale LANG="en_GB.UTF-8"
    echo -e "[ ${GREEN}DONE${NC} ]"
fi

#==[ certbot ]===============================================
if [ ! -d "/etc/letsencrypt/" ]; then
    echo -n "Install certbot                     "
    (dnf install -y certbot python3-certbot-nginx) >> ./install_reqad.log 2>&1
	if [[ "${EMAIL}" != "" ]]; then
    	(certbot -n --agree-tos -m ${EMAIL} register) >> ./install_reqad.log 2>&1
	else
    	(certbot -n --agree-tos --register-unsafely-without-email register) >> ./install_reqad.log 2>&1
	fi
    (systemctl enable --now certbot-renew.timer) >> ./install_reqad.log 2>&1
    echo -e "[ ${GREEN}DONE${NC} ]"
fi

if [ ! -d "/etc/letsencrypt/live/${HOSTNAME}/" ]; then
    printf '%-35.35s ' "Get cert for ${HOSTNAME}"
    (certbot certonly -n --standalone -d ${HOSTNAME}) >> ./install_reqad.log 2>&1
    if [ -d "/etc/letsencrypt/live/${HOSTNAME}/" ]; then
        echo -e "[ ${GREEN}DONE${NC} ]"
    else
        echo -e "[ ${RED}ERROR${NC} ]"
    fi
fi

#==[ exim local ]=============================================
IS_EXIM=$(rpm -qa | grep -E "^exim\-4" | wc -l)
if [ "${IS_EXIM}" -lt 1 ]; then
	echo -n "Install exim (local connections)    ";
	(dnf install -y exim) >> ./install_reqad.log 2>&1
	sed -i '/primary_hostname =/a\ \ndisable_ipv6 = true\nlocal_interfaces = 127.0.0.1.25' /etc/exim/exim.conf
	(systemctl enable --now exim) >> ./install_reqad.log 2>&1 
	(csf -ra) >> ./install_reqad.log 2>&1
	echo -e "[ ${GREEN}DONE${NC} ]"
fi


#==[ reqad ]==================================================
# "Running" needs the package too: after the rpm is removed, the old panel nginx
# can still be running, and systemd then calls reqad active with nothing installed.
reqad_ok() { rpm -q --quiet reqad && systemctl is-active --quiet reqad; }

if rpm -q --quiet reqad && ! systemctl is-active --quiet reqad; then
    if [ "$(systemctl list-unit-files "reqad.service" | grep "reqad.service" | awk {'print $2'})" == "enabled" ]; then
        (systemctl start reqad) >> ./install_reqad.log 2>&1
    fi
fi

if ! reqad_ok; then
	# A leftover panel nginx from a removed package would keep 2087 busy
	rpm -q --quiet reqad || (systemctl stop reqad) >> ./install_reqad.log 2>&1

	# remi-release-<EL>.rpm is built for the newest minor release (it requires
	# redhat-release >= 9.9, say), so a server still on 9.8 takes remi-release-9.8
	REMI_VER=$(. /etc/os-release 2>/dev/null; echo "${VERSION_ID}")
	case "${REMI_VER}" in "${EL}".*) ;; *) REMI_VER="${EL}" ;; esac
	(dnf install -y "https://rpms.remirepo.net/enterprise/remi-release-${REMI_VER}.rpm" \
		|| dnf install -y "https://rpms.remirepo.net/enterprise/remi-release-${EL}.rpm") >> ./install_reqad.log 2>&1
	(dnf install -y https://repo.reqad.net/el${EL}/RPMS/x86_64/reqad-repo-1.0.2-1.el${EL}.noarch.rpm) >> ./install_reqad.log 2>&1

	# dnf modularity only exists on EL8; mariadb/mysql ship as plain packages from EL9 on.
	if [ "${EL}" -eq 8 ]; then
		(dnf -y module disable mysql) >> ./install_reqad.log 2>&1
		(dnf -y module enable mariadb) >> ./install_reqad.log 2>&1
	fi

	# nginx must come from the reqad repo, not appstream. reqad requires nginx,
	# so disable/exclude the appstream nginx BEFORE installing reqad, otherwise
	# dnf pulls stock nginx as a dependency and install-nginx-php.sh is skipped.
	# Distro-agnostic: detect the appstream repo id (Rocky/Alma/RHEL/Oracle/CentOS
	# Stream all contain "appstream" in the id) instead of editing a named repo file.
	(
		yum-config-manager --enable reqad
		dnf -y module reset nginx
		dnf -y module disable nginx
		ASREPO=$(dnf -q repolist --all 2>/dev/null | awk 'tolower($1) ~ /appstream/{print $1; exit}')
		[ -n "${ASREPO}" ] && dnf config-manager --save --setopt="${ASREPO}.exclude=nginx*"
	) >> ./install_reqad.log 2>&1

	(dnf -y install reqad) >> ./install_reqad.log 2>&1
	# A rerun over an older reqad: bring it to the newest (a no-op when it is)
	(dnf -y upgrade reqad) >> ./install_reqad.log 2>&1
	#echo -e "[ ${GREEN}DONE${NC} ]"

    (systemctl enable reqad --now) >> ./install_reqad.log 2>&1

	echo -n "Installing Reqad                    ";
    if systemctl is-active --quiet reqad; then
        echo -e "[ ${GREEN}OK${NC} ]"
    else
        echo -e "[ ${RED}ERROR${NC} ]"
        LOGFILE=$(readlink -f ./install_reqad.log)
        if rpm -q --quiet reqad; then
            echo -e "\n The reqad package is installed but its service did not start:\n"
            systemctl status reqad --no-pager -l 2>&1 | head -n 20 | sed 's/^/   /'
        else
            # dnf's own words (a failed %pre, a missing dependency...) are in the log
            echo -e "\n The reqad package was not installed. Last lines of ${LOGFILE}:\n"
            tail -n 30 ./install_reqad.log | sed 's/^/   /'
        fi
        echo -e "\n Full log: ${LOGFILE}\n"
        exit 1
    fi
else
	echo -n "Reqad status                        ";
    echo -ne "[${GREEN} RUNNING ${NC}] "
    echo -n 'reqad '
    echo -n `rpm -qi reqad | grep 'Version' | awk {'print $3'}`
fi
echo

#==[ country database ]=======================================
# DB-IP Lite (/var/lib/reqad/geoip): countries in the visitor stats, site logs
# and ModSecurity's Blocked list, and nginx's geoip2 module when it is used.
# The nightly cron only gets it at 04:41; fetch it now so countries work from
# the start. --auto: nothing to do when this month's file is already there.
if [ -x /usr/local/reqad/bin/reqad ]; then
    echo -n "Country database (DB-IP Lite)       ";
    if (/usr/local/reqad/bin/reqad stats geoip --auto --quiet) >> ./install_reqad.log 2>&1 \
       && [ -s /var/lib/reqad/geoip/dbip-country-lite.mmdb ]; then
        echo -e "[ ${GREEN}DONE${NC} ]"
    else
        # not fatal: the nightly cron tries again
        echo -e "[ ${YELLOW}LATER${NC} ]"
    fi
fi

#==[ firmware ]===============================================
# kernel-core asks for linux-firmware, so every kernel update would bring the
# blobs back. On a KVM guest reqad-firmware-stub (reqad repo, hence only now)
# stands in for it: its Obsoletes remove linux-firmware and the other firmware
# packages (iwl*, alsa-sof, ...) in the same transaction, and keep them out.
# Then the exclude added before the update can go. If the stub can't be
# installed the exclude stays, and the installed linux-firmware keeps kernel
# updates working.
case "${VIRT}" in
    kvm|qemu)
	if ! rpm -q --quiet reqad-firmware-stub; then
	    printf '%-35.35s ' "Firmware stub (${VIRT} guest)"
	    (dnf -y install reqad-firmware-stub) >> ./install_reqad.log 2>&1
	    if rpm -q --quiet reqad-firmware-stub; then
	        sed -i -e '/^exclude=linux-firmware$/d' \
	               -e 's/^exclude=linux-firmware,/exclude=/' \
	               -e 's/^\(exclude=.*\),linux-firmware\b/\1/' /etc/dnf/dnf.conf
	        echo -e "[ ${GREEN}DONE${NC} ]"
	    else
	        echo -e "[ ${RED}ERROR${NC} ]"
	    fi
	fi ;;
esac

#==[ updates from the added repos ]===========================
# The first update ran before EPEL, Remi and the reqad repo were set up, and
# some packages came in before their newest copy could be seen: epel-release
# from the distro's extras, reqad-repo from a fixed URL, exim (local delivery)
# from EPEL before the reqad repo with its own build was there. Bring them up
# to date now, before the mail stack below configures exim.
if [ "$1" != "--skip-update" ]; then
    echo -n "Updates from the added repos        ";
    if (dnf -y --refresh upgrade) >> ./install_reqad.log 2>&1; then
        echo -e "[ ${GREEN}DONE${NC} ]"
    else
        # not fatal: the server's own updates try again
        echo -e "[ ${YELLOW}LATER${NC} ]"
    fi
fi

#==[ panel features ]=========================================
# ini_switch KEY 0|1: set a [reqad] switch in server-software.ini, adding the
# key right under [reqad] when the file does not have it yet.
ini_switch() {
	local ini=/usr/local/reqad/etc/server-software.ini
	[ -f "${ini}" ] || return 0
	if grep -q "^$1=" "${ini}"; then
		sed -i "s/^$1=.*/$1=$2/" "${ini}"
	else
		sed -i "/^\[reqad\]/a $1=$2" "${ini}"
	fi
}

echo -n "WordPress Toolkit                   ";
ini_switch wptoolkit "${WITH_WPTOOLKIT}"
if [ "${WITH_WPTOOLKIT}" == "1" ]; then
	echo -e "[ ${GREEN}ON${NC} ]"
else
	echo -e "[ ${YELLOW}OFF${NC} ]"
fi

echo -n "App installer                       ";
ini_switch app_installer "${WITH_APP_INSTALLER}"
if [ "${WITH_APP_INSTALLER}" == "1" ]; then
	echo -e "[ ${GREEN}ON${NC} ]"
else
	echo -e "[ ${YELLOW}OFF${NC} ]"
fi

install_email() {
	if [ "${WITH_EMAIL}" == "1" ]; then
		/usr/local/reqad/scripts/install/install-exim-dovecot.sh
	else
		echo -n "Email stack (exim/dovecot)          ";
		echo -e "[ ${YELLOW}SKIPPED${NC} ]"
		sed -i 's/^email=.*/email=0/' /usr/local/reqad/etc/server-software.ini
	fi
}

if [ "${TEMPLATE}" == "" ]
        then
        TEMPLATE="nginx_php-fpm"
fi

if [ "${TEMPLATE}" == "nginx_php-fpm" ]
	then
	/usr/local/reqad/scripts/install/install-nginx-php.sh && \
	/usr/local/reqad/scripts/install/install-mariadb.sh && \
	install_email && \
	/usr/local/reqad/scripts/install/install-wp-cli.sh && \
	/usr/local/reqad/scripts/install/install-monit.sh
fi

if [ "${TEMPLATE}" == "apache_modphp" ] || [ "${TEMPLATE}" == "apache_phpfpm" ]
	then
	APACHE_TEMPLATE="${TEMPLATE}" /usr/local/reqad/scripts/install/install-apache-modphp.sh && \
	/usr/local/reqad/scripts/install/install-mariadb.sh && \
	install_email && \
	/usr/local/reqad/scripts/install/install-wp-cli.sh && \
	/usr/local/reqad/scripts/install/install-monit.sh
fi
