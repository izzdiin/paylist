#!/bin/bash
set -e
export JAVA_HOME=/home/warganet/jdk17
export PATH=$JAVA_HOME/bin:/home/warganet/gradle-8.9/bin:$PATH
export ANDROID_HOME=/opt/android-sdk
export ANDROID_SDK_ROOT=/opt/android-sdk
cd /home/warganet/paylist-a53-test
echo "== source hashes =="
sha256sum app/src/main/java/com/netter/paylist/EvidenceHold.kt \
  app/src/main/java/com/netter/paylist/HistoryActivity.kt \
  app/src/main/java/com/netter/paylist/Sender.kt \
  app/src/main/java/com/netter/paylist/Store.kt \
  app/src/test/java/com/netter/paylist/StoreSenderTest.kt
echo "== unit test =="
~/gradle-8.9/bin/gradle cleanTestDebugUnitTest testDebugUnitTest \
  --no-daemon --console=plain \
  -Dorg.gradle.jvmargs='-Xmx1024m' \
  -Dkotlin.daemon.jvm.options='-Xmx512m' 2>&1 | tail -20
grep -h 'tests=' app/build/test-results/testDebugUnitTest/*.xml | \
  sed 's/.*tests="\([0-9]*\)" skipped="\([0-9]*\)" failures="\([0-9]*\)" errors="\([0-9]*\)".*/tests=\1 skipped=\2 failures=\3 errors=\4/'
grep -ho 'testcase name="[^"]*"' app/build/test-results/testDebugUnitTest/*.xml | \
  grep -iE 'evidence|hold|stale|nonHeld' || true
echo DONE
