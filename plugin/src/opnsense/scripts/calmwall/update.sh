#!/bin/sh

# CalmWall update worker, run through OPNsense's firmware launcher: it holds the firmware lock and
# writes OPNsense's progress log, so no second update can start. "updates.php finish" runs after
# the package step, in the installed version.

PATH=/bin:/sbin:/usr/bin:/usr/sbin:/usr/local/bin:/usr/local/sbin
umask 022
REQUEST="UPDATE CALMWALL"

. /usr/local/opnsense/scripts/firmware/config.sh

ACTION=${1}
ARG=${2}
OK=0
# the repository keys and settings this package owns, before the other version replaces it
BEFORE=$(mktemp -t calmwall.XXXXXX)
${PKG} query '%Fp' os-calmwall 2>/dev/null | grep '^/usr/local/etc/calmwall/pkg/' | sort > "${BEFORE}"

case "${ACTION}" in
install)
	output_txt "CalmWall: updating to ${ARG} from the signed CalmWall repository"
	if echo "${ARG}" | grep -Eqx '[0-9]+\.[0-9]+(\.[0-9]+)?(_[0-9]+)?' &&
	    output_cmd ${PKG} -R /usr/local/etc/calmwall/pkg/repos install -y -r CalmWall "os-calmwall-${ARG}"; then
		OK=1
	fi
	;;
undo)
	output_txt "CalmWall: installing the saved package ${ARG}"
	if [ -f "${ARG}" ] && output_cmd ${PKG} add -f "${ARG}"; then
		OK=1
	fi
	;;
*)
	output_txt "CalmWall: unknown action"
	rm -f "${BEFORE}"
	output_done
	;;
esac

# pkg add -f keeps files of the other version: remove those the package does not own, but only
# with a complete file list (an empty one would remove CalmWall itself)
if [ "${OK}" = "1" ]; then
	OWNED=$(mktemp -t calmwall.XXXXXX)
	if ${PKG} query '%Fp' os-calmwall > "${OWNED}" && grep -qx /usr/local/opnsense/scripts/calmwall/apply.php "${OWNED}"; then
		sort -o "${OWNED}" "${OWNED}"
		find /usr/local/opnsense -ipath '*calmwall*' -type f | sort | comm -23 - "${OWNED}" | while read -r F; do
			output_txt "CalmWall: removed stale ${F}"
			rm -f "${F}"
		done
		find /usr/local/opnsense -ipath '*calmwall*' -type d -empty -delete
		# only what the replaced package owned: a file put there by hand stays for Health to report
		comm -23 "${BEFORE}" "${OWNED}" | while read -r F; do
			output_txt "CalmWall: removed stale ${F}"
			rm -f "${F}"
		done
	else
		output_txt "CalmWall: the package file list could not be read, no old files removed"
	fi
	rm -f "${OWNED}"
fi
rm -f "${BEFORE}"

output_cmd /usr/local/opnsense/scripts/calmwall/updates.php finish ${OK}
output_done keep-log
