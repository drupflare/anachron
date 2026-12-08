#!/bin/sh
# phpcs exits 16 when every staged file is excluded by phpcs.xml.dist, which is not a violation
./vendor/bin/phpcs -- "$@"
status=$?
if [ "$status" -eq 16 ]; then
	exit 0
fi
exit "$status"
