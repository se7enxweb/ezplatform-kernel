#!/usr/bin/env bash
# Runs the new tests while the corrections are put in one after the other, and compares each result with the expected one.
failed=0
cd project || exit 1
package=vendor/se7enxweb/ezplatform-kernel
run() { # <expected: pass|fail> <name> <command...>
    local expected=$1 name=$2 result=pass
    shift 2
    echo "::group::$name"
    "$@" || result=fail
    echo "::endgroup::"
    if [ "$result" = "$expected" ]; then echo "AS EXPECTED  $name: $result"; else echo "UNEXPECTED   $name: $result, expected $expected"; failed=1; fi
}
unit() { vendor/bin/phpunit -c $package/phpunit.xml --bootstrap $package/tests/project-bootstrap.php --colors=never --testdox --filter "$1"; }
round() { # <name> <counts> <file found> <written again> <PostgreSQL>
    run "$2" "$1, counts" unit 'LegacyStorage(Image)?FileRowReaderTest'
    run "$3" "$1, file found" unit 'LegacyDFSClusterDatabaseTest::testAStoredFileIsFound'
    run "$4" "$1, file written again" unit 'LegacyDFSClusterDatabaseTest::testAFileExponentialDeleted'
    run "$5" "$1, PostgreSQL" php ../check/pg.php
}
put() { git -C ../package apply --index "../check/$1.patch" || exit 1; }
put 1-tests;  round 'without the fixes' fail fail fail fail
put 2-count;  round 'counts' pass pass fail fail
put 3-again;  round 'written again' pass pass pass fail
put 4-pgsql;  round 'all' pass pass pass pass
exit $failed
