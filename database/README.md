# Database Directory Guide

This directory contains MySQL initialization and data import scripts for the DECancer Portal.

## Entity-Relationship Diagram

![Entity-relationship diagram for the DECancer Portal database](images/er_diagram_database.png)

## Files

### 00_init_database_v1.sql
**Purpose:** Creates the database schema and table structure

**Warning:** This script drops and recreates `decancer_portal`. Run it only for a fresh or disposable database; it deletes existing data in that database.

**What it does:**
- Creates the `decancer_portal` database (UTF-8 unicode support)
- Defines 14 tables with appropriate data types and constraints:
  - `Sex_Types` - Lookup table for sex values (Female, Male, Other)
  - `Race_Types` - Lookup table for race values (8 categories from CSV data)
  - `Patients` - Patient demographic information (now uses foreign keys for sex and race)
  - `Cancer_Types` - Supported cancer types
  - `Users` - Staff accounts (researcher, oncologist, admin roles; no patient login)
  - `Audit_Log` - Audit events associated with staff accounts and affected records
  - `Samples` - Biosamples from patients; collection date is required and age at collection is calculated from the patient's date of birth and that date
  - `Diagnosis` - Cancer diagnoses and staging
  - `Diagnosis_Samples` - Many-to-many links between diagnoses and samples
  - `Biomarkers` - Blood biomarker definitions
  - `Biomarker_Measurements` - Measured biomarker values per sample
  - `Predictions` - Model prediction results
  - `Prediction_Scores` - Cancer-specific prediction scores
  - `Prediction_Feedback` - User feedback on predictions

**Foreign Key Relationships:**
- `Patients.Sex_Type_ID` → `Sex_Types.Sex_Type_ID` (required)
- `Patients.Race_Type_ID` → `Race_Types.Race_Type_ID` (required)
- Patient clinical records remain separate from staff login accounts
- `Samples.Patient_ID` → `Patients.Patient_ID` (required)
- `Samples.Sample_ID` is the generated identifier used for predictions; `Samples.Sample_Code` is an optional, unique external code
- `Samples.Collection_Date` and `Patients.Date_of_Birth` are required; age at collection is derived with `TIMESTAMPDIFF(YEAR, Date_of_Birth, Collection_Date)` rather than stored
- `Diagnosis.Patient_ID` → `Patients.Patient_ID` (required)
- `Diagnosis.Cancer_ID` → `Cancer_Types.Cancer_ID` (required)
- `Diagnosis_Samples.Diagnosis_ID` → `Diagnosis.Diagnosis_ID` (required; deleting a diagnosis removes its links)
- `Diagnosis_Samples.Sample_ID` → `Samples.Sample_ID` (required; deleting a linked sample is restricted)
- Database triggers ensure each linked diagnosis and sample belong to the same patient
- `Biomarker_Measurements.Sample_ID` → `Samples.Sample_ID` (required)
- `Audit_Log.Actor_User_ID` → `Users.User_ID` (optional; deleting a user retains the log and clears the user ID)

`Audit_Log` records action type, affected entity, outcome, actor, and timestamp.
`Actor_Username` is a historical snapshot of the username at the time of the
event, not a copy intended to track the user's current username. This preserves
the audit record if the username later changes or the user account is deleted.
The table contains no change details and remains empty until application code
writes audit events.

### 01_data_import_v1.sql
**Purpose:** Populates the database with test data

**Data included:**
- Cancer types (Normal, Breast, Colorectum, Esophagus, Liver, Lung, Ovary, Pancreas, Stomach)
- Biomarkers (39 blood biomarkers from the CancerSEEK panel)
- 1,803 synthetic patients with realistic demographics
- 1,803 biosamples with mutation data
- 14 of the 1,817 records in `cancerseek_data/table6.csv` were omitted (13 Normal and one Breast) as each omitted row has at least one missing protein biomarker value.
- Diagnoses linked to patients, samples, and cancer types
- Biomarker measurements (39 values per sample)

**Run second:** After `00_init_database_v1.sql`

### 02_test_data_v1.sql
**Purpose:** Provides a manual query gallery and examples of transactional and invalid-input operations.

**What it does:**
- Sample SELECT queries demonstrating data relationships
- Read-only reference queries for common operations
- A prediction/feedback transaction that rolls back
- Invalid statements near the end that are expected to fail; run these one at a time
- Prediction query 6 returns 835 rows in the clean optional demo import; with only the base import it returns no rows. Later model runs can change the live result count.

**Use:** Optional, after `01_data_import_v1.sql`, when you want to inspect example queries interactively. This SQL file is not an assertion-based test runner; use `check_database.py` for repeatable PASS/FAIL checks.

### check_database.py
**Purpose:** Runs repeatable database integrity, reference-data, transaction, and constraint checks.

The checker connects using the repository `.env` settings, refuses to run if
`MYSQL_DATABASE` is not `decancer_portal`, and never initializes or truncates
the database. It executes all read-only examples in sections 1–12 of
`02_test_data_v1.sql`, checks the base cohort and relationships, then inserts
temporary prediction/score/feedback rows and invalid test rows inside
transactions that are rolled back.

The account needs permission to read the schema and perform the tested inserts
and deletes. A successful run ends with `All database checks passed. Test
writes were rolled back.`

### 03_import_predictions.sql
**Purpose:** Loads precomputed demo predictions and cancer-specific scores so the portal has prediction results to display without running the model.

**Run:** Optional, after `01_data_import_v1.sql`. This script is not required to create the schema or make new predictions through FastAPI.

**Warning:** The script deletes all existing rows from `Prediction_Scores` and `Predictions` before importing its demo data. Deleting predictions also cascades to their `Prediction_Feedback` records. Run it only on a demo/test database if you are okay losing those records.

## Setup Instructions

### Using SQLTools (Recommended in VS Code)

1. Install SQLTools and SQLTools MySQL/MariaDB driver
2. Add a MySQL connection in SQLTools (localhost, port 3306)
3. Execute files in order:
   - `00_init_database_v1.sql` → Creates schema
   - `01_data_import_v1.sql` → Loads test data
   - Optionally inspect `02_test_data_v1.sql` for manual query examples
   - `03_import_predictions.sql` → Optionally loads precomputed demo predictions; see the warning above

### Using Command Line

Run these commands from the repository root:

```bash
# Initialize schema
mysql -h 127.0.0.1 -u root -p < database/00_init_database_v1.sql

# Import data
mysql -h 127.0.0.1 -u root -p decancer_portal < database/01_data_import_v1.sql

# Optional demo predictions (skip if prediction/feedback records must be preserved)
mysql -h 127.0.0.1 -u root -p decancer_portal < database/03_import_predictions.sql
```

Run the automated database checks after configuring `.env` and installing the
Python requirements:

```bash
python database/check_database.py
```

The checker works with either base data or optional demo predictions. Counts
for predictions, scores, feedback, and audit events are reported as live
values because the application can add them. The expected imported cohort is
1,803 patients, samples, diagnoses, and diagnosis/sample links, with 70,317
biomarker measurements. Every imported sample must have exactly 39
measurements; every imported seed patient must have a sample. Later portal
records can increase table counts, so the checker uses minimum cohort counts
and checks relationships rather than expecting an untouched database.

`02_test_data_v1.sql` is a query gallery, not an automated test runner. Its
section 14 contains statements that should fail; do not execute the whole file
as a batch expecting a clean exit status. The checker runs those scenarios
individually and verifies the resulting constraint errors.

### For Existing Databases

If you have an existing database with the old `Sex` and `Race` columns, run the migration script:

```bash
mysql -h 127.0.0.1 -u root -p decancer_portal < database/migrations/01_add_race_sex_types_v1.sql
```

For a database that has already been updated through migration 09, run the preflight query at the top of migration 10 separately and confirm it returns no rows. Then apply the migration:

```bash
mysql -h 127.0.0.1 -u root -p decancer_portal < database/migrations/10_enforce_diagnosis_sample_patient_match.sql
```

Deleting a sample linked to a diagnosis is now blocked. Remove or update the diagnosis's sample reference before deleting that sample.

After applying the prior applicable migrations through 10, create the audit table on an existing database with:

```bash
mysql -h 127.0.0.1 -u root -p decancer_portal < database/migrations/11_create_audit_log_table.sql
```

The table stores audit events only after the application is updated to insert them.

After applying the prior applicable migrations through 11, run the preflight query in migration 12 separately. If it returns no rows, apply the migration:

```bash
mysql -h 127.0.0.1 -u root -p decancer_portal < database/migrations/12_calculate_age_from_collection_date.sql
```

After migration 12, run the preflight query in migration 13 separately. If it
returns no rows, apply the migration:

```bash
mysql -h 127.0.0.1 -u root -p decancer_portal < database/migrations/13_normalize_diagnosis_sample_links.sql
```

## Data Characteristics

- **Synthetic Data:** All patient names, photos, dates of birth, and countries are synthetically generated
- **CancerSEEK source cohort:** Cohen et al. reported blood protein and DNA-based measurements from 1,005 patients with breast, colorectal, esophageal, liver, lung, ovarian, pancreatic, or gastric cancer, alongside 812 cancer-free controls (1,817 individuals total). The cohort supports evaluating both cancer detection and cancer-type localization.
- **Citation:** Cohen, J.D., et al. (2018). “Detection and localization of surgically resectable cancers with a multi-analyte blood test.” *Science*, 359(6378), 926–930. [https://doi.org/10.1126/science.aar3247](https://doi.org/10.1126/science.aar3247)
- **Sample Size:** 1,803 synthetic patients and 1,803 biosamples
- **Coverage:** 8 cancer types plus healthy controls
- **Mutations:** Mutation data comes from the CancerSEEK dataset used for this project, where each sample has at most one recorded mutation; mutation attributes are therefore stored on `Samples`. If future data allows multiple mutations per sample, store them in a separate `Sample_Mutations` table with one row per mutation.
- **Categorical Values:** Normalized sex and race values using lookup tables

## Schema Design Notes

- Uses InnoDB for transaction support and foreign key enforcement
- UTF-8mb4 character set for international support
- Timestamps with CURRENT_TIMESTAMP for audit trails
- Lookup tables for categorical data (Sex, Race) for data normalization
- Cascade/set null options on foreign keys for data consistency
- RESTRICT on lookup table foreign keys prevents accidental deletion of reference data

### Normalization and current scope

The current 14-table schema is designed to satisfy 1NF, 2NF, and 3NF for the
portal features it implements:

- **1NF:** Fields contain scalar values. Repeating biomarker readings and
  prediction scores are rows in `Biomarker_Measurements` and
  `Prediction_Scores`, rather than repeating columns on their parent records.
- **2NF:** In tables with composite keys, non-key fields depend on the complete
  key. For example, a measurement `Value` depends on both `Sample_ID` and
  `Biomarker_ID`; a prediction `Probability` depends on both `Prediction_ID`
  and `Cancer_ID`.
- **3NF:** Descriptive lookup values live in their own tables, so patient rows
  store sex/race IDs and prediction scores store cancer IDs. Sample age is
  derived from birth and collection dates instead of duplicating a value that
  could become inconsistent. Staff accounts are separate from patient
  clinical records.

The composite primary keys on the link tables and foreign-key relationships
are listed above. The automated checker verifies the reference data, seed
relationships, and key integrity rules against the live database.

## Python Integration

The backend uses static OrdinalEncoders for consistent categorical encoding:
- See `src/static_encoders.py` for the encoder definitions
- Sex and race are encoded using fixed categories from the CSV data
- Encoders handle unknown values by mapping them to -1 (indicating "Other")
- This ensures consistent encoding across model training and inference pipelines

## Migration Reference

### migrations/01_add_race_sex_types_v1.sql
**Purpose:** Updates an existing database to normalize sex and race values.

**What it does:**
- Creates `Sex_Types` and `Race_Types` lookup tables
- Migrates existing patient data to use foreign keys
- Adds foreign key constraints after migrating the data

Skip this migration for a fresh installation using `00_init_database_v1.sql`.
The fresh-install import maps the source's zero-based sex and race codes to
one-based IDs in the lookup tables.

### migrations/02_split_sample_mutation_details.sql
Adds `Protein_Change`, `Coding_Change`, and `Genomic_Change` to `Samples` and
backfills them from `Mutation_Detail`. It keeps the legacy columns for review.
Back up the database and verify the migration's final review query returns no
rows before continuing.

### migrations/03_drop_legacy_mutation_columns.sql
Removes `Mutation_Detail`, `Position`, and their old index after the values
copied by migration 02 have been verified.

### migrations/04_drop_model_feature_name.sql
Removes the generated `Biomarkers.Model_Feature_Name` column after the CLI and
SQL examples have been updated. Run only on a database that still has it.

### migrations/05_simplify_predictions.sql
Removes `Predictions.Missing_Cancer_Score` and `Predictions.User_ID`, including
the user foreign key. Run only if those columns exist, after backing up.

### migrations/06_remove_seed_admin_and_patient_accounts.sql
Shows sample-uploader and feedback reference counts, then removes the seeded
`admin` and `patient1` accounts. Review the counts first; preserve or reassign
referenced records rather than deleting account history.

### migrations/07_remove_patient_user_link.sql
Drops `Users.Patient_ID` and removes `patient` from the `Users.Role` enum. Run
only after migration 06 succeeds and no patient-role accounts remain. Patient
clinical records are retained.

### migrations/08_remove_user_activity_fields.sql
Drops the unused account activity fields. Run only on an existing database
that still has them.

### migrations/09_make_sample_code_optional.sql
Allows `Samples.Sample_Code` to be `NULL` when no external sample code is
available. Existing sample codes and the unique constraint are preserved.

### migrations/10_enforce_diagnosis_sample_patient_match.sql
Ensures a diagnosis can reference only a sample belonging to the same patient.
Run its preflight query first and resolve any mismatches; the migration
replaces the sample foreign key with a composite foreign key and restricts
deletion of samples referenced by diagnoses.

### migrations/11_create_audit_log_table.sql
Creates `Audit_Log` on an existing database after the prior applicable
migrations. It does not add PHP event logging by itself.

### migrations/12_calculate_age_from_collection_date.sql
Makes `Samples.Collection_Date` required and removes the stored
`Age_At_Collection` column. Run its preflight query first and correct missing
dates, dates before birth, or stored-age mismatches.

### migrations/13_normalize_diagnosis_sample_links.sql
Creates `Diagnosis_Samples`, copies existing diagnosis/sample links, and
removes `Diagnosis.Sample_ID`. Run its preflight query first and resolve any
patient/sample mismatches. The migration adds triggers to enforce same-patient
ownership and an index needed to retain the `Samples.Patient_ID` foreign key.
Back up the database before applying it.

