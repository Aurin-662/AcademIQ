# Samples (not committed)

`fetch-samples.sh` downloads the sample images used by the demo data and the service tests:

- `fingerprint/` from the SourceAFIS for Java test resources (Apache-2.0 repository).
- `iris/` from the open-iris unit-test mocks (MIT repository).

The image files are ignored by git (see `.gitignore`). They are for testing only,
not an enrolment dataset. Real simulation datasets go in `storage/simulation/`.
