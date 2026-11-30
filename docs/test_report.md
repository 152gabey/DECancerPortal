# DECancer Portal Test Report

## Current verification

Run against the configured local MySQL database and repository environment on
30 November 2026:

| Scenario | Expected result | Actual result | Status |
|---|---|---|---|
| SQL query sections 1–12 | Read-only data inspection and relationship queries execute | All 25 statements executed without SQL errors; key seed counts, sample completeness, date validity, and same-patient link results were checked against their expected conditions | Pass |
| Seed tables and live row counts | Base import has 1,803 patients, samples, diagnoses, and diagnosis/sample links; 70,317 measurements. The optional prediction import supplies demo predictions. | 1,803 patients, samples, diagnoses, and diagnosis/sample links; 70,317 measurements; 838 predictions, 1,513 scores, 0 feedback rows, 12 audit events. Lookup counts: 3 sex, 8 race, 9 cancer, 39 biomarkers, 2 staff accounts. | Pass |
| Biomarker completeness | Every sample has exactly 39 measurements | No incomplete samples | Pass |
| Patient/sample relationship | Every patient has a sample | No patients without samples | Pass |
| Clinical integrity | Dates are valid and diagnosis/sample links belong to the same patient; cancer-free diagnoses have no stage/treatment and cancer diagnoses include stage/treatment | 0 invalid date rows, 0 cross-patient links, and 0 staging/treatment integrity errors | Pass |
| Prediction, score, and feedback transaction | Insert a prediction, eight scores, and feedback; verify top score and cascade delete; rollback leaves baseline unchanged | Top score was Colorectum at 0.81. Cascade removed scores and feedback. Rollback restored counts to 838 predictions, 1,513 scores, and 0 feedback rows. | Pass |
| Constraint scenarios | All 11 invalid operations are rejected by the intended constraint or trigger | All 11 rejected: duplicate keys 1062, foreign keys 1452/1451, checks 3819, required fields 1048/1364, and cross-patient trigger 1644 / SQLSTATE 45000. Each operation was rolled back. | Pass |
| Repeatable database verifier | All read-only checks and rollback/constraint scenarios pass against configured MySQL | `python database/check_database.py`: all 9 grouped checks passed; test writes were rolled back | Pass |
| FastAPI prediction response handling | Return a payload on success; map missing/invalid sample, MySQL failure, missing model, and unexpected failure to 404/422/503/503/500 | Success and all five error mappings passed in handler-level tests; database details were not exposed to the client. | Pass |
| FastAPI health endpoints | Liveness needs no database; database health closes a successful connection and reports a mocked outage | All three health tests passed. | Pass |
| Python suite | Existing tests pass | `./.venv/bin/python -m pytest -q`: 9 passed | Pass |
| PHP syntax | Every frontend PHP file parses | `php -l` passed for all 22 PHP files | Pass |

The live prediction, score, and audit counts reflect the current database
state; they can change as the portal is used. The seed/reference counts for
patients, samples, diagnoses, and measurements match the original import.

The automated Python tests mock the model runner and database connector. They
do not run model inference or exercise PHP/browser behavior. The SQL transaction
and constraint checks did use MySQL; all test writes were rolled back.

## Model evaluation data

The model page displays precomputed held-out test-set confusion matrices,
precision, recall, F1, accuracy, and AUC. These figures are not recalculated by
the test suite. Cancer-specific test groups are small and no external
validation is shown, so these values do not establish performance on new
populations or clinical reliability.

## Repeatable checks

Run from the repository root with MySQL configured in `.env`:

```sh
./.venv/bin/python -m pytest -q
find frontend -name '*.php' -print0 | xargs -0 -n1 php -l
./.venv/bin/python database/check_database.py
```

The checker requires permission for its temporary inserts/deletes, rolls back
all test writes, and refuses to run unless the configured database is
`decancer_portal`. `02_test_data_v1.sql` is for interactive query examples;
section 14 contains intentionally invalid statements and should not be run as
one batch. The initialization script drops and recreates `decancer_portal`;
use a disposable database if setting up from scratch.

## Coverage gaps

- Python tests do not cover PHP form validation, authorization, uploads, or
  browser workflows automatically.
- The model results are precomputed; the automated suite does not recalculate
  evaluation metrics or provide external validation.
