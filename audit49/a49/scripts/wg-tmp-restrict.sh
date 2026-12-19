#!/bin/bash
set -u
docker exec warganet-staging sh -c 'ls -la /tmp/a49-* 2>/dev/null | awk "{print \$1, \$5, \$9}"; chmod 600 /tmp/a49-* 2>/dev/null; echo sesudah:; ls -la /tmp/a49-* 2>/dev/null | awk "{print \$1, \$9}"'
