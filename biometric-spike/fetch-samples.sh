#!/bin/sh
set -eu
cd "$(dirname "$0")"
mkdir -p samples/fingerprint samples/iris

SAFIS=https://raw.githubusercontent.com/robertvazan/sourceafis-java/master/src/test/resources/com/machinezoo/sourceafis
IRIS=https://raw.githubusercontent.com/worldcoin/open-iris/main/tests/unit_tests/pipelines/mocks

fetch() { [ -s "$2" ] || curl -fsSL -o "$2" "$1"; }

fetch "$SAFIS/probe.png"       samples/fingerprint/probe.png
fetch "$SAFIS/matching.png"    samples/fingerprint/genuine.png
fetch "$SAFIS/nonmatching.png" samples/fingerprint/impostor.png
fetch "$IRIS/anonymized.png"   samples/iris/eye.png
echo "samples ready in biometric-spike/samples/"
