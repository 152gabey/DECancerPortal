# DECancer Portal Test Report

## Verification run

| Scenario | Expected result | Actual result | Status |
|---|---|---|---|
| API handler outcomes | Return a successful payload; map missing/invalid sample, MySQL error, missing model, and unexpected error to 404/422/503/503/500 | Nine focused tests passed, including sanitized database-error handling and mocked health checks | Pass |
| Database seed and integrity queries | Seed counts, relationships, features, and reference query results match `database/02_test_data_v1.sql` | All 27 query result checks matched. Counts included 1,803 patients, 1,803 samples, and 70,317 biomarker measurements; all integrity checks passed | Pass |
| Prediction transaction and rollback | Prediction, scores, and feedback can be written and removed; rollback leaves no test rows | Transaction and cascade checks passed; rows were rolled back | Pass |
| Invalid database operations | All 11 invalid inserts/deletes fail with their expected constraint errors | All failed as expected: duplicate keys 1062, foreign keys 1452/1451, checks 3819, required fields 1048/1364, and ownership trigger SQLSTATE 45000 | Pass |
| Anonymous access and login | Protected pages redirect to login; valid users reach the dashboard; invalid password shows a generic error | Verified over local HTTP | Pass |
| Role access | Researchers see Trends and Top influence; oncologists cannot access Trends | Verified researcher dashboard features and oncologist HTTP 403 restriction | Pass |
| Patient form | Invalid required fields do not write a row; valid fields create and open a patient | Both cases passed; temporary patient was removed and seed count restored | Pass |
| Separate Samples and Predictions pages | Sample entry redirects with generated `Sample_ID`; Predictions shows the selected sample before running it | Manual and CSV sample entries opened Predictions with the ID prefilled; prediction rendered results for that ID | Pass |
| Bulk TSV upload | Save multiple samples and provide a prediction link for each generated ID | Two-row TSV upload produced two direct prediction links; test rows were removed | Pass |
| Prediction feedback | Feedback is saved for the prediction | One feedback record was verified, then removed with the temporary prediction | Pass |
| PHP syntax | All frontend PHP files parse | All 18 PHP files passed `php -l` | Pass |
| Patch whitespace | No whitespace errors | `git diff --check` completed successfully | Pass |

The automated Python tests are handler-level tests: prediction and database
functions are mocked. The separate end-to-end check used the configured local
database and trained models. Run the automated tests with:

```sh
./.venv/bin/python -m pytest -q
```
