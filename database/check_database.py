"""Verify a DECancer Portal database without leaving test rows behind.

Run from the repository root after installing requirements and configuring .env:
    python database/check_database.py

The script requires MySQL write permission for the transaction and constraint
checks. Every test write is rolled back. It never initializes or truncates data.
"""

from __future__ import annotations

import math
import sys
import uuid
from collections.abc import Callable
from pathlib import Path

from mysql.connector import Error

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

from backend.app.config import settings
from backend.app.database import create_connection


SEED_PATIENTS = 1803
SEED_MEASUREMENTS = SEED_PATIENTS * 39
failures: list[str] = []


def check(label: str, operation: Callable[[], None]) -> None:
    """Run one check and collect failures so one issue does not hide others."""
    try:
        operation()
    except Exception as error:  # Report connector and assertion errors alike.
        failures.append(f"{label}: {type(error).__name__}: {error}")
        print(f"FAIL {label}: {error}")
    else:
        print(f"PASS {label}")


def scalar(cursor, sql: str, params: tuple = ()) -> int:
    """Run a single-value query and return the result as an integer."""
    cursor.execute(sql, params)
    row = cursor.fetchone()
    return int(row[0])


def verify_reference_counts(cursor) -> None:
    """Check fixed lookup counts and minimum imported-cohort row counts."""
    # Lookup counts are fixed by the model's supported categories and features.
    expected = {
        "Sex_Types": 3,
        "Race_Types": 8,
        "Cancer_Types": 9,
        "Biomarkers": 39,
    }
    for table, count in expected.items():
        actual = scalar(cursor, f"SELECT COUNT(*) FROM `{table}`")
        assert actual == count, f"{table}: expected {count}, found {actual}"

    # These tables may grow as the portal is used, so protect the imported
    # cohort with minimums instead of requiring the live count to stay exact.
    minimums = {
        "Users": 2,
        "Patients": SEED_PATIENTS,
        "Samples": SEED_PATIENTS,
        "Diagnosis": SEED_PATIENTS,
        "Diagnosis_Samples": SEED_PATIENTS,
        "Biomarker_Measurements": SEED_MEASUREMENTS,
    }
    for table, minimum in minimums.items():
        actual = scalar(cursor, f"SELECT COUNT(*) FROM `{table}`")
        assert actual >= minimum, f"{table}: expected at least {minimum}, found {actual}"

    # These application-owned tables can change during normal portal use.
    dynamic = {}
    for table in ("Predictions", "Prediction_Scores", "Prediction_Feedback", "Audit_Log"):
        dynamic[table] = scalar(cursor, f"SELECT COUNT(*) FROM `{table}`")
    print(f"  Live application row counts: {dynamic}")


def verify_read_only_gallery(cursor) -> None:
    """Ensure all human-readable SELECT examples still execute on current schema."""
    gallery = (ROOT / "database" / "02_test_data_v1.sql").read_text(encoding="utf-8")
    read_only = gallery.split("-- 13. Prediction tables:", maxsplit=1)[0]
    read_only = "\n".join(
        line for line in read_only.splitlines() if not line.lstrip().startswith("--")
    )
    statement_count = 0
    for statement in read_only.split(";"):
        statement = statement.strip()
        if not statement:
            continue
        cursor.execute(statement)
        if cursor.with_rows:
            cursor.fetchall()
        statement_count += 1
    assert statement_count == 25, f"Expected 25 query examples, found {statement_count}"


def verify_measurements(cursor) -> None:
    """Require exactly 39 protein measurements for every stored sample."""
    incomplete = scalar(
        cursor,
        """SELECT COUNT(*) FROM (
             SELECT s.Sample_ID
             FROM Samples s LEFT JOIN Biomarker_Measurements m USING (Sample_ID)
             GROUP BY s.Sample_ID
             HAVING COUNT(m.Biomarker_ID) <> 39
           ) AS incomplete_samples""",
    )
    assert incomplete == 0, f"{incomplete} samples do not have exactly 39 measurements"


def verify_seed_patients_have_samples(cursor) -> None:
    """Require every patient inserted by the seed import to have its sample."""
    missing = scalar(
        cursor,
        """SELECT COUNT(*) FROM Patients p
           LEFT JOIN Samples s USING (Patient_ID)
           WHERE s.Sample_ID IS NULL AND p.Patient_ID BETWEEN 1 AND %s""",
        (SEED_PATIENTS,),
    )
    assert missing == 0, f"{missing} imported seed patients have no sample"


def verify_dates_and_ownership(cursor) -> None:
    """Check valid collection/birth dates and same-patient diagnosis links."""
    invalid_dates = scalar(
        cursor,
        """SELECT COUNT(*) FROM Samples s
           JOIN Patients p USING (Patient_ID)
           WHERE s.Collection_Date IS NULL OR p.Date_of_Birth IS NULL
              OR s.Collection_Date < p.Date_of_Birth""",
    )
    assert invalid_dates == 0, f"{invalid_dates} sample/patient date errors"

    mismatches = scalar(
        cursor,
        """SELECT COUNT(*) FROM Diagnosis_Samples ds
           JOIN Diagnosis d USING (Diagnosis_ID)
           JOIN Samples s USING (Sample_ID)
           WHERE d.Patient_ID <> s.Patient_ID""",
    )
    assert mismatches == 0, f"{mismatches} diagnosis/sample patient mismatches"


def verify_clinical_fields(cursor) -> None:
    """Check the imported diagnoses' stage/treatment rules by cancer status."""
    cancer_free_errors = scalar(
        cursor,
        """SELECT COUNT(*) FROM Diagnosis d
           JOIN Cancer_Types ct USING (Cancer_ID)
           WHERE d.Diagnosis_ID BETWEEN 1 AND %s
             AND ct.is_cancer_free = 1
             AND (d.Cancer_Stage IS NOT NULL OR d.Treatment IS NOT NULL)""",
        (SEED_PATIENTS,),
    )
    cancer_errors = scalar(
        cursor,
        """SELECT COUNT(*) FROM Diagnosis d
           JOIN Cancer_Types ct USING (Cancer_ID)
           WHERE d.Diagnosis_ID BETWEEN 1 AND %s
             AND ct.is_cancer_free = 0
             AND (d.Cancer_Stage IS NULL OR d.Treatment IS NULL)""",
        (SEED_PATIENTS,),
    )
    assert cancer_free_errors == 0, f"{cancer_free_errors} cancer-free diagnoses have stage/treatment"
    assert cancer_errors == 0, f"{cancer_errors} cancer diagnoses lack stage/treatment"


def verify_reference_sample(cursor) -> None:
    """Check a known sample's 39 values and its encoded model input fields."""
    cursor.execute(
        """SELECT COUNT(*) FROM Biomarker_Measurements m
           JOIN Samples s USING (Sample_ID)
           WHERE s.Sample_Code = 'CRC 456 PLS 1'"""
    )
    assert cursor.fetchone()[0] == 39, "reference sample should have 39 biomarker measurements"
    cursor.execute(
        """SELECT FIELD(rt.Race_Name,'Asian','Black','Black/Hispanic','Caucasian',
                          'Caucasian/Hispanic','Hispanic','Other','Unknown')-1,
                         FIELD(st.Sex_Name,'Female','Male')-1,
                         s.Omega_Score,
                         TIMESTAMPDIFF(YEAR,p.Date_of_Birth,s.Collection_Date)
           FROM Samples s
           JOIN Patients p USING (Patient_ID)
           JOIN Race_Types rt USING (Race_Type_ID)
           JOIN Sex_Types st USING (Sex_Type_ID)
           WHERE s.Sample_Code='CRC 456 PLS 1'"""
    )
    row = cursor.fetchone()
    assert row is not None and row[:2] == (3, 0) and row[3] == 59
    assert math.isclose(float(row[2]), 2.45, rel_tol=0, abs_tol=1e-9), row


def verify_prediction_transaction(connection, cursor) -> None:
    """Test prediction writes and cascades, then roll the entire test back."""
    marker = f"dbt-{uuid.uuid4().hex[:12]}"
    prediction_id = None
    try:
        # Create one temporary prediction, all eight cancer scores, and feedback.
        cursor.execute(
            """INSERT INTO Predictions
               (Sample_ID, Pancancer_Probability, Prediction_Result, Model_Version)
               VALUES (1, 0.93, 'cancer', %s)""",
            (marker,),
        )
        prediction_id = cursor.lastrowid
        scores = [(prediction_id, cancer_id, probability) for cancer_id, probability in [
            (2, 0.02), (3, 0.81), (4, 0.01), (5, 0.01),
            (6, 0.05), (7, 0.02), (8, 0.07), (9, 0.01),
        ]]
        cursor.executemany(
            "INSERT INTO Prediction_Scores (Prediction_ID,Cancer_ID,Probability) VALUES (%s,%s,%s)",
            scores,
        )
        # Confirm that the highest of the inserted cancer scores is Colorectum.
        cursor.execute(
            """INSERT INTO Prediction_Feedback
               (Prediction_ID,User_ID,Feedback_Type,Feedback_Comment)
               VALUES (%s,3,'correct','database check')""",
            (prediction_id,),
        )
        cursor.execute(
            """SELECT ct.Cancer_Name, ps.Probability
               FROM Prediction_Scores ps JOIN Cancer_Types ct USING (Cancer_ID)
               WHERE ps.Prediction_ID=%s ORDER BY ps.Probability DESC LIMIT 1""",
            (prediction_id,),
        )
        assert cursor.fetchone() == ("Colorectum", 0.81)

        # Deleting the prediction must cascade to both dependent tables.
        cursor.execute("DELETE FROM Predictions WHERE Prediction_ID=%s", (prediction_id,))
        cursor.execute(
            """SELECT (SELECT COUNT(*) FROM Prediction_Scores WHERE Prediction_ID=%s),
                      (SELECT COUNT(*) FROM Prediction_Feedback WHERE Prediction_ID=%s)""",
            (prediction_id, prediction_id),
        )
        assert cursor.fetchone() == (0, 0), "deleting a prediction should cascade to scores and feedback"
    finally:
        connection.rollback()

    # Ensure the rollback removed the temporary prediction from the database.
    remaining = scalar(cursor, "SELECT COUNT(*) FROM Predictions WHERE Model_Version=%s", (marker,))
    assert remaining == 0, "rollback left the temporary prediction behind"


def verify_constraint_failures(connection, cursor) -> None:
    """Confirm invalid writes fail for their intended key/check/trigger rule."""
    suffix = uuid.uuid4().hex[:10]
    cases = [
        # Duplicate external identifiers must be rejected by the unique key.
        (
            "duplicate sample code",
            "INSERT INTO Samples (Sample_Code,Patient_ID,Uploaded_By,Collection_Date,Omega_Score) "
            "VALUES ('CRC 455 PLS 1',1,2,'2020-01-01',1.0)",
            {1062},
        ),
        # A sample cannot refer to a patient ID that does not exist.
        (
            "missing patient foreign key",
            f"INSERT INTO Samples (Sample_Code,Patient_ID,Uploaded_By,Collection_Date,Omega_Score) "
            f"VALUES ('DBT-{suffix}-1',999999,2,'2020-01-01',1.0)",
            {1452},
        ),
        # The overall cancer probability must be within the inclusive 0..1 range.
        (
            "probability check",
            "INSERT INTO Predictions (Sample_ID,Pancancer_Probability,Prediction_Result,Model_Version) "
            "VALUES (1,1.5,'cancer','test')",
            {3819},
        ),
        # Collection date is required for each sample.
        (
            "required collection date",
            f"INSERT INTO Samples (Sample_Code,Patient_ID,Uploaded_By,Collection_Date,Omega_Score) "
            f"VALUES ('DBT-{suffix}-2',1,2,NULL,1.0)",
            {1048},
        ),
        # Mutant allele frequency must be a percentage from 0 through 100.
        (
            "allele frequency check",
            f"INSERT INTO Samples (Sample_Code,Patient_ID,Uploaded_By,Collection_Date,Omega_Score,Mutant_Allele_Frequency) "
            f"VALUES ('DBT-{suffix}-3',1,2,'2020-01-01',1.0,150)",
            {3819},
        ),
        # Patient sex must reference an existing lookup row.
        (
            "invalid sex foreign key",
            "INSERT INTO Patients (FirstName,LastName,Date_of_Birth,Sex_Type_ID,Race_Type_ID) "
            "VALUES ('DB Check','Person','1980-01-01',999,8)",
            {1452},
        ),
        # A patient with existing clinical records cannot be deleted.
        ("delete patient with dependents", "DELETE FROM Patients WHERE Patient_ID=1", {1451}),
        # Usernames are unique across staff accounts.
        (
            "duplicate username",
            f"INSERT INTO Users (Username,Email,Password_Hash,FirstName,LastName,Role) "
            f"VALUES ('researcher1','dbt-{suffix}@example.invalid','x','DB Check','User','researcher')",
            {1062},
        ),
        # Date of birth is mandatory for patient records.
        (
            "required date of birth",
            "INSERT INTO Patients (FirstName,LastName,Sex_Type_ID,Race_Type_ID) "
            "VALUES ('DB Check','No DOB',1,1)",
            {1048, 1364},
        ),
        # Trigger prevents linking a diagnosis to another patient's sample.
        (
            "cross-patient ownership trigger",
            "INSERT INTO Diagnosis_Samples (Diagnosis_ID,Sample_ID) VALUES (1,2)",
            {1644},
        ),
        # Linked samples are restricted from deletion while diagnoses reference them.
        ("delete sample linked to diagnosis", "DELETE FROM Samples WHERE Sample_ID=1", {1451}),
    ]
    for label, statement, expected_errors in cases:
        try:
            cursor.execute(statement)
        except Error as error:
            connection.rollback()
            assert error.errno in expected_errors, (
                f"{label}: expected {expected_errors}, received {error.errno} "
                f"(SQLSTATE {error.sqlstate})"
            )
            if label == "cross-patient ownership trigger":
                assert error.sqlstate == "45000", f"unexpected trigger SQLSTATE {error.sqlstate}"
        else:
            connection.rollback()
            raise AssertionError(f"{label}: invalid operation unexpectedly succeeded")


def main() -> int:
    """Connect only to the project database, run checks, and return CI status."""
    if settings.database_name != "decancer_portal":
        raise SystemExit(
            f"Refusing to run against MYSQL_DATABASE={settings.database_name!r}; "
            "expected 'decancer_portal'."
        )

    connection = create_connection()
    connection.autocommit = False
    cursor = connection.cursor()
    try:
        checks = [
            # Check immutable lookup data and presence of the imported cohort.
            ("reference and seed row counts", lambda: verify_reference_counts(cursor)),
            # Catch stale or invalid example SELECTs after schema/data changes.
            ("read-only SQL examples (sections 1–12)", lambda: verify_read_only_gallery(cursor)),
            # Enforce completeness and consistency rules on imported samples.
            ("39 measurements per sample", lambda: verify_measurements(cursor)),
            # The seed patients are expected to have the source sample they were imported with.
            ("every imported seed patient has a sample", lambda: verify_seed_patients_have_samples(cursor)),
            # Check sample dates and the cross-table patient ownership invariant.
            ("sample dates and diagnosis/sample ownership", lambda: verify_dates_and_ownership(cursor)),
            # Verify the seed diagnoses have stage/treatment data consistent with cancer status.
            ("diagnosis stage/treatment consistency", lambda: verify_clinical_fields(cursor)),
            # Compare a known sample against documented model-feature encodings.
            ("reference sample/model input", lambda: verify_reference_sample(cursor)),
            # Exercise inserts and ON DELETE cascades; rollback leaves no test row behind.
            ("prediction, scores, feedback, cascade, and rollback", lambda: verify_prediction_transaction(connection, cursor)),
            # Send malformed inserts/deletes and require the relevant DB rule to reject them.
            ("invalid writes rejected by constraints", lambda: verify_constraint_failures(connection, cursor)),
        ]
        for label, operation in checks:
            check(label, operation)
    finally:
        connection.rollback()
        cursor.close()
        connection.close()

    if failures:
        print(f"\n{len(failures)} database check(s) failed.")
        return 1
    print("\nAll database checks passed. Test writes were rolled back.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
