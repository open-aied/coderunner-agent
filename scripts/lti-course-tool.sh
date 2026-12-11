#!/usr/bin/env bash
# Register a course-level LTI 1.3 tool of the official Moodle with this site, in two steps.
# Runs plugins/local_coderunner_agent/cli/lti_course_tool.php inside the Moodle container.
#
#   scripts/lti-course-tool.sh prepare "PROG101 2027"
#   scripts/lti-course-tool.sh complete <regid> <official Moodle URL> <client ID> <deployment ID>
#   scripts/lti-course-tool.sh show <regid>
#   scripts/lti-course-tool.sh list
#   scripts/lti-course-tool.sh publickey
#
# See docs/lti-1.3-integration.md §8. MOODLE_CONTAINER overrides the container name (default cra-moodle).
set -euo pipefail

CONTAINER="${MOODLE_CONTAINER:-cra-moodle}"
CLI=/var/www/html/moodle/local/coderunner_agent/cli/lti_course_tool.php

run() { docker exec -u www-data "${CONTAINER}" php "${CLI}" "$@"; }

usage() { sed -n '2,11p' "$0" | sed 's/^# \{0,1\}//'; exit "${1:-2}"; }

case "${1:-}" in
    prepare)   [ $# -eq 2 ] || usage; run --prepare --name="$2" ;;
    complete)  [ $# -eq 5 ] || usage; run --complete --regid="$2" --platform="$3" --clientid="$4" --deploymentid="$5" ;;
    show)      [ $# -eq 2 ] || usage; run --show --regid="$2" ;;
    list)      run --list ;;
    publickey) run --publickey ;;
    -h|--help) usage 0 ;;
    *)         usage ;;
esac
