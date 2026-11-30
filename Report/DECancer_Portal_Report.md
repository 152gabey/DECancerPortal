# DECancer Portal: BIOM9450 project report

30 November 2026 · Christina

## 1. Introduction and aims

The DECancer Portal is a web application where oncologists and researchers can store blood-sample data, run a liquid-biopsy cancer prediction model, and review the results. Patients have no access.

The model comes from the DECancer paper. It uses 39 blood protein biomarkers plus age, sex, race and an omega (Ω) score to separate cancer from cancer-free samples for eight cancer types (breast, colorectum, esophagus, liver, lung, ovary, pancreas, stomach), plus a combined pan-cancer model. The data are the CancerSEEK tables: 1,817 records, of which 1,803 were imported, because 14 rows had a missing protein value. All patient names, dates of birth, photos and countries in the portal are synthetic.

The work was split three ways:

- **Database** (Anna): the MySQL schema `decancer_portal`, data import, and the link between the website and the model.
- **Machine learning** (Gauri): the training pipeline, model evaluation and the saved models.
- **Website** (Christina): the PHP pages, roles and security, the JavaScript features, the audit-trail calls and the user manual.

The portal's aims are to let staff find patients, add patients, samples and diagnoses, get a prediction for a saved sample with an explanation of which protein influenced it, record feedback on a prediction, and see summaries such as mutation trends. Every action that views or changes data is written to an audit log.

## 2. System architecture

The portal has three parts that talk through a shared MySQL database: a PHP website, a FastAPI prediction service, and the trained model files.

| Part | Technology | Job |
|---|---|---|
| Website (`frontend/`) | PHP 8, HTML, CSS, JavaScript | Login, pages, forms, role checks, audit logging |
| Database | MySQL, 14 tables | Patients, samples, biomarker values, diagnoses, predictions, feedback, users, audit log |
| Prediction service (`backend/app/`) | Python, FastAPI | Reads a saved sample, runs the models, saves the prediction |
| Models (`Results/test/`) | scikit-learn Random Forest `.pkl` files | One cancer-versus-healthy model per cancer type plus pan-cancer |

The website reaches the database through PDO with prepared statements. It never loads the model files itself: it sends a `Sample_ID` to the FastAPI service, which does the work. Database settings live in one `.env` file at the repository root, shared by PHP and Python, and that file is not committed to Git.

## 3. Database design: keys and normalisation

The schema has 14 tables in InnoDB, so foreign keys are enforced. Every table has a primary key; link tables use a composite primary key made of the two columns they join. The diagram below is the team's entity-relationship diagram, and the table after it lists each table's keys.

![Entity-relationship diagram of the DECancer Portal database](../database/images/er_diagram_database.png)

| Table | Primary key | Foreign keys (and what they point to) |
|---|---|---|
| `Sex_Types` | `Sex_Type_ID` | none |
| `Race_Types` | `Race_Type_ID` | none |
| `Cancer_Types` | `Cancer_ID` | none |
| `Users` | `User_ID` | none |
| `Patients` | `Patient_ID` | `Sex_Type_ID` → `Sex_Types`; `Race_Type_ID` → `Race_Types` |
| `Samples` | `Sample_ID` | `Patient_ID` → `Patients`; `Uploaded_By` → `Users` |
| `Diagnosis` | `Diagnosis_ID` | `Patient_ID` → `Patients`; `Cancer_ID` → `Cancer_Types` |
| `Diagnosis_Samples` | `Diagnosis_ID` + `Sample_ID` | `Diagnosis_ID` → `Diagnosis`; `Sample_ID` → `Samples` |
| `Biomarkers` | `Biomarker_ID` | none |
| `Biomarker_Measurements` | `Sample_ID` + `Biomarker_ID` | `Sample_ID` → `Samples`; `Biomarker_ID` → `Biomarkers` |
| `Predictions` | `Prediction_ID` | `Sample_ID` → `Samples`; `Highest_Biomarker_ID` → `Biomarkers` |
| `Prediction_Scores` | `Prediction_ID` + `Cancer_ID` | `Prediction_ID` → `Predictions`; `Cancer_ID` → `Cancer_Types` |
| `Prediction_Feedback` | `Feedback_ID` | `Prediction_ID` → `Predictions`; `User_ID` → `Users`; `Suggested_Cancer_ID` → `Cancer_Types` |
| `Audit_Log` | `Log_ID` | `Actor_User_ID` → `Users` (set to NULL if the user is deleted) |

Other unique keys protect real-world identifiers: `Users.Username`, `Users.Email`, `Cancer_Types.Cancer_Code`, `Biomarkers.Name`, `Samples.Sample_Code`, and the pair `Prediction_Feedback(Prediction_ID, User_ID)`, which allows one feedback entry per user per prediction.

### How the keys are used on the website

Each row shown in an HTML table is identified by its primary key. The patient list links every row to `patient.php?id=<Patient_ID>`, the patient page links each sample to `predict.php` with its `Sample_ID`, and a prediction's feedback is tied to its `Prediction_ID`. The pages never identify a record by name, because names are not unique.

### Normalisation

The schema is in third normal form (3NF). The changes below were made on purpose and are recorded as numbered migrations in `database/migrations/`.

- **First normal form (atomic values, no repeating groups).** The 39 protein values are stored as one row each in `Biomarker_Measurements`, not as 39 columns on `Samples`. The eight cancer scores of a prediction are rows in `Prediction_Scores`, not eight columns. The mutation text that arrived as one string was split into separate columns for protein, coding and genomic change (migration 02).
- **Second normal form (no partial dependence on a composite key).** In `Biomarker_Measurements`, `Value` depends on both the sample and the biomarker. In `Prediction_Scores`, `Probability` depends on both the prediction and the cancer type. Descriptive facts such as a protein's unit sit in `Biomarkers`, which depends on the biomarker alone.
- **Third normal form (no dependence between non-key columns).** Sex, race and cancer-type names live once in lookup tables, and `Patients` and `Diagnosis` store only their IDs (migration 01). Age at collection was removed from `Samples` because it can be calculated from the patient's date of birth and the sample's collection date (migration 12), so it can never disagree with them.
- **Many-to-many links.** A diagnosis can rest on several samples and a sample can support several diagnoses, so `Diagnosis.Sample_ID` was replaced by the link table `Diagnosis_Samples` (migration 13). Database triggers make sure a diagnosis and a sample linked together belong to the same patient.

Two choices are deliberate. `Audit_Log.Actor_Username` repeats the username so the log still reads correctly if the account is later renamed or deleted. And `Samples` holds one mutation per sample in its own columns; a separate mutations table would be the next step if a sample needed several mutations.

## 4. How the model was trained

The models are Random Forest classifiers trained to tell cancer from healthy samples, one for each of the eight cancer types and one pan-cancer model. This section summarises Gauri's pipeline as written in `docs/model_pipeline.md`.

**Data and split.** The CancerSEEK tables (`table4.csv`, `table5.csv`, `table6.csv`) hold 1,817 records. In the pan-cancer run, 80% (1,453 records) trained the model and 20% (364 records) were held out for testing, stratified by tumour source and cancer stage. The model has 43 inputs: 39 proteins, the omega score, age, race and sex.

**Pipeline.** `main_cancerseek.py` runs three steps: recursive feature elimination to look for useful feature sets, hyperparameter optimisation, and a final run that writes the saved model files (`RandomForestModel.pkl`) and the figures.

**Choosing the classifier.** Four classifiers were compared on the cancer dataset.

| Classifier | Average AUC |
|---|---|
| Random Forest | 1.00 |
| Support Vector Machine | 0.998 |
| Logistic Regression | 0.908 |
| Multi-layer Perceptron | 0.804 |

Random Forest scored highest and became the default.

**Hyperparameters.** A grid search over the Random Forest settings favoured `n_estimators=300`, `max_depth=20`, `max_features='sqrt'`, `min_samples_leaf=1`, `class_weight='balanced'` and `random_state=42`, with a mean AUC of about 0.98 to 0.99 across cancer types. Using `'sqrt'` features per split gave the best single setting (mean AUC 0.9898, against 0.9723 for all features).

**Feature selection.** Four methods were compared (univariate ANOVA, MultiSURF, KDE-MultiSURF and the intersection of ANOVA and MultiSURF). MultiSURF was first chosen, but almost every cancer type scored about the same or lower with the selected features than with all 43, so the final models use all features.

**Test-set results.** On the held-out test split, the area under the ROC curve (AUC) was:

| Cancer type | Test AUC |
|---|---|
| Liver | 0.947 |
| Lung | 0.939 |
| Colorectum | 0.924 |
| Stomach | 0.900 |
| Breast | 0.895 |
| Pancreas | 0.895 |
| Pan-cancer | 0.881 |
| Ovary | 0.859 |
| Esophagus | 0.679 |

Esophagus is the weakest model. The website's **Model performance** page shows the ROC curve, confusion matrix and metrics for each model, and only for test data; training-set scores are not displayed.

## 5. How the portal accesses the model

The website never opens a model file. It asks the FastAPI service to predict for a sample that is already saved in the database. This follows `docs/model_integration.md`.

1. A user saves a sample on `samples.php` (or by bulk upload). The 39 biomarker values are written to `Biomarker_Measurements` in one transaction and the page returns a `Sample_ID`.
2. The user opens `predict.php` for that sample, checks the patient and sample details, and presses **Run prediction**.
3. `predict.php` sends `POST /api/predict/sample/{sample_id}` to the FastAPI service. The default address is `http://127.0.0.1:8000`, and `PREDICTION_API_URL` overrides it. No biomarker values travel in the request.
4. FastAPI (`backend/app/main.py`, then `run_prediction.py`) checks that the sample exists, then reads the 39 biomarker values, the omega score, the patient's race and sex, and the age worked out from date of birth and collection date. These 43 values are put in the same order used in training.
5. It loads the `RandomForestModel.pkl` for each cancer type, calls `predict_proba`, and saves one row in `Predictions` and the cancer scores in `Prediction_Scores` in a single transaction. If the insert fails, nothing is saved.
6. It returns JSON: the prediction ID, the eight cancer scores, the highest-scoring cancer type, the pan-cancer probability and the result. PHP shows these on the page, with a feedback form beneath.

Errors are mapped to clear HTTP codes, and PHP shows the message so the user can retry without re-entering the sample.

| Status | Meaning |
|---|---|
| 404 | No sample exists with that `Sample_ID` |
| 422 | The sample lacks biomarker values or has a sex or race value the model does not support |
| 503 | A database error, or a model file is missing |
| 500 | Any other prediction error |

For local use, FastAPI runs with `uvicorn backend.app.main:app --reload` and the website with `php -S 127.0.0.1:3000 -t frontend`. They need different ports, because both default to 8000 otherwise.

## 6. The website: pages and roles

Only staff can sign in, with one of three roles: oncologist, researcher or admin. A patient account, or a wrong username or password, gets the same generic error, so the login page does not reveal which usernames exist. Every page except the login page redirects to the login page when nobody is signed in.

Researchers and admins see two extra things: the **Trends** and **Training** pages, and the **Top influence** card on the dashboard. Oncologists get a 403 error if they type those addresses, and the links are hidden from their menu.

| Page | What it does | Who |
|---|---|---|
| Dashboard (`index.php`) | Count tiles, a chart of one protein's average level per cancer type, recent predictions and patients | All staff; Top influence card for researchers and admins |
| Patients (`patients.php`) | Search by name or ID; filter by cancer type, stage and sex; 15 per page | All staff |
| Patient detail (`patient.php`) | Profile and photo, latest diagnosis, latest prediction with feedback, samples, a Mutation card, and all 39 biomarkers against the cancer-free average | All staff |
| Add patient (`add_patient.php`) | New patient record with optional photo | All staff |
| Add diagnosis (`add_diagnosis.php`) | New diagnosis for a patient, optionally linked to that patient's samples | All staff |
| Add sample (`samples.php`) | One sample with 39 biomarkers and optional mutation fields; opens Predictions | All staff |
| Bulk upload (`upload_sample.php`) | Up to 200 samples from a TSV file, with optional mutation columns and a downloadable template | All staff |
| Predictions (`predict.php`) | Run the model on a saved sample, view scores, give feedback | All staff |
| Biomarkers (`biomarkers.php`) | The 39 proteins with average levels by diagnosis and a live search box | All staff |
| Model performance (`model.php`) | ROC curve, confusion matrix and metrics per model (test set) | All staff |
| About (`about.php`) | How a liquid biopsy and the model work, and how to read a result | All staff |
| Trends (`trends.php`) | Samples with a mutation per selected gene, split by diagnosis | Researchers and admins |
| Training (`training.php`) | The training and feature-selection choices with reported comparisons | Researchers and admins |

Patient photos are not public files. They are stored outside the web folder and shown only through `photo.php`, which checks that the user is signed in.

## 7. JavaScript and AJAX features

Three pages update without a full reload. All three are optional layers on top of working PHP pages: if JavaScript is off or a request fails, the normal form or link still works.

| Feature | Page | What happens |
|---|---|---|
| Live patient search | `patients.php` | Typing in the search box, changing a filter or clicking a page number updates the results table and page links without reloading the page |
| Dashboard chart | `index.php` | Choosing a protein from the dropdown redraws the chart and its subtitle; the *Show* button is hidden when JavaScript runs |
| Biomarker filter | `biomarkers.php` | Typing in the search box hides the rows that do not match and updates the "shown" count |

**The AJAX pattern used on the patients and dashboard pages.** PHP always builds the complete page. JavaScript asks for the same page again in the background with `fetch(url)`, reads the returned HTML with `DOMParser`, and copies one labelled section (the results, or the chart area) into the page you are looking at. `history.replaceState` then updates the address bar so the filtered view can be bookmarked or reloaded. If the request fails, the script sends the browser to that address the normal way.

Three details keep the live search well-behaved. Typing waits 300 ms after the last key before sending a request (a *debounce*), so one request goes out per pause rather than one per letter. The results fade slightly while loading. And the page-number links are caught with one click handler on the results container, so they keep working after the results have been replaced.

The Biomarkers filter needs no server request. All 39 rows are already on the page, so the script only toggles each row's `hidden` property by comparing the typed text with a lower-case name stored on the row.

## 8. Security and audit trail

The portal handles medical-style data, so security was built in from the start, even though all data in it are synthetic.

| Risk | What the portal does |
|---|---|
| Stolen passwords | Passwords are stored only as PHP `password_hash()` values and checked with `password_verify()`. The plain password is never stored. |
| Session hijacking | The session ID is replaced at login with `session_regenerate_id(true)`. |
| Unauthorised access | Every page checks the session. Role checks run on the server (`requireRole`), not just by hiding links. Patients cannot sign in. |
| SQL injection | All database access uses PDO prepared statements, so typed text is never joined into a query. |
| Cross-site scripting | Every value printed into a page goes through an escaping helper (`htmlspecialchars`). |
| Cross-site request forgery | Forms that change data (add patient, add sample, bulk upload, add diagnosis, predictions and feedback) carry a random token that is checked on submit. |
| Unsafe file uploads | Patient photos must be real JPEG, PNG or WebP images (checked by reading the image, not trusting the file name), at most 2 MB and 6000 × 6000 pixels. They are saved under a random name outside the web folder and are served only by `photo.php` to signed-in users. Bulk upload is limited to 200 rows and every row is validated before anything is saved. |
| Leaked secrets | Database settings are in a `.env` file that Git ignores, as is the `uploads/` folder. |
| Bad data | Foreign keys, check constraints and triggers in the database refuse impossible records, for example a diagnosis linked to another patient's sample. |

### Audit trail

The `Audit_Log` table records who did what, to which record, with what outcome, and when. Each entry holds the user ID and username, an action type, an entity type and ID, an outcome (`success`, `failure` or `denied`) and a microsecond timestamp. Logging is done by one helper, `audit_log()`, which cannot stop a page working if the log write itself fails.

| Action | Logged when |
|---|---|
| `login` | A user signs in; also failed logins (`failure`) and valid accounts with a disallowed role (`denied`) |
| `logout` | A user signs out |
| `view_patient` | A patient page is opened, which is also where mutation data is shown |
| `add_patient`, `add_diagnosis`, `add_sample`, `upload_samples` | A record is created; failed saves are logged as `failure` |
| `run_prediction`, `submit_feedback` | A prediction is run (success or failure) or feedback is saved |
| `view_trends` | The Trends page is opened |

The log stores no field values, only the event. It does not yet record every page view or the 403 error an oncologist sees on a researcher-only page; those are possible extensions.

## 9. Mutations, data notes and limitations

### Proteins first, with a modest mutation view

The DECancer paper predicts cancer from blood proteins, not from mutations, so the model and most of the portal are built around the 39 proteins. The source data do include mutation information for some samples, and the project brief asks for mutation features, so the portal also supports mutation data in four places:

- **Patient page:** a Mutation card shows gene, mutation type, protein, coding and genomic change, chromosome and mutant allele frequency for the selected sample, or "No mutation recorded".
- **Add sample and bulk upload:** seven optional mutation fields. If any is filled in, the gene is required.
- **Trends page:** the number of samples with a mutation in each chosen gene, split by diagnosis.
- **Audit log:** opening a patient page, where mutations are shown, is recorded.

Mutant allele frequency is stored as a percentage from 0 to 100, as in the CancerSEEK data, and the database refuses values outside that range.

### Reading the data correctly

- A mutation does not mean cancer. Some cancer-free samples in the source data carry mutations, including in common genes such as TP53, so the Trends page shows them under their own diagnosis, with samples that have no linked diagnosis labelled "No diagnosis".
- A sample can be linked to more than one diagnosis. On Trends it is counted under each diagnosis, so the diagnosis columns can add up to more than the Total column, which counts each sample once.
- 14 of the 1,817 source records were left out because a protein value was missing.

### Limitations

- Staff only: there are no patient logins, by design.
- The model accepts the sex values Female and Male. A patient saved with another value can be recorded but cannot be used for a prediction.
- Esophagus has the weakest model (test AUC 0.679).
- A sample holds one mutation. A separate mutations table would be needed for several.
- The Model performance and Training pages show precomputed results, not live calculations.
- The audit log records actions, not changed values, and does not yet log access-denied page loads.
- All data are synthetic. Predictions are research estimates and must not be used for medical decisions.

## 10. Testing

The full results are in `docs/test_report.md`. The checks that matter most for the website are below. All passed.

| Area | What was checked | Result |
|---|---|---|
| Database seed | 27 count and integrity queries match `02_test_data_v1.sql` (1,803 patients, 1,803 samples, 70,317 biomarker measurements) | Pass |
| Invalid database operations | 11 bad inserts and deletes are refused (duplicate keys, foreign keys, check constraints, required fields, same-patient trigger) | Pass |
| Login and roles | Signed-out visitors go to the login page; a wrong password gives a generic error; an oncologist gets HTTP 403 on Trends | Pass |
| Add patient | Invalid fields write nothing; a valid form creates the patient and opens their page | Pass |
| Add sample and prediction | Manual and CSV entry open Predictions with the new `Sample_ID`; the prediction runs and is saved | Pass |
| Bulk TSV upload | Two rows save and each gets a prediction link | Pass |
| Feedback | Feedback is saved once per user per prediction and shown on the patient page | Pass |
| Audit log | Login, logout, view patient, add patient, add diagnosis, add sample, upload and prediction events appear in `Audit_Log` | Pass |
| Python API | 9 handler tests for 404, 422, 503 and 500 responses | Pass |
| PHP syntax | Every PHP file passes `php -l` | Pass |

The Python tests mock the prediction and database functions. A separate end-to-end run used the real local database and the trained models.
