# DECancer Portal: user manual and website review guide

This folder holds the DECancer portal website. It is written in PHP, HTML and CSS and reads from the configured MySQL database (`decancer_portal`). This guide explains setup, common staff workflows, and how to check the pages.

## 1. Run it on your computer

You need PHP 8 and MySQL installed, with PHP's `pdo_mysql` and `curl` extensions enabled.

1. **Use a checkout containing this frontend and the `database/` directory.**
2. **Set up the database** if you haven't already: run `database/00_init_database_v1.sql`, then `database/01_data_import_v1.sql`. The initialization script drops and recreates `decancer_portal`; use it only for a fresh or disposable database. For an existing database, see the migration notes in `database/README.md`.
3. **Configure database access** in the repository-root `.env` file. If you have not created it yet:
   ```sh
   cp .env.example .env
   ```
   Set `MYSQL_HOST`, `MYSQL_PORT`, `MYSQL_DATABASE`, `MYSQL_USER` and `MYSQL_PASSWORD` there. The PHP frontend and Python model/backend use these same settings, so configure them once.
4. **Test accounts are ready** after importing `01_data_import_v1.sql`. Passwords are only test credentials:

   | Username | Role | Password |
   |---|---|---|
   | `researcher1` | Researcher | `TestPassword123` |
   | `oncologist1` | Oncologist | `TestPassword123` |

   Do not use these credentials or expose this database on a public network in production.
5. **Start the website**, from the top folder of the repo:
   ```sh
   php -S 127.0.0.1:3000 -t frontend
   ```
6. Open <http://127.0.0.1:3000/login.php>.

For the Python environment and FastAPI startup steps, follow the **Portal stack quick start** in the repository [README](../README.md).

## 2. Accounts to try

| Username | Role | Password | What to expect |
|---|---|---|---|
| `researcher1` | Researcher | `TestPassword123` | Sees everything, including **Trends** and the **Top influence** card on the dashboard |
| `oncologist1` | Oncologist | `TestPassword123` | No **Trends** link and no **Top influence** card |

These are throwaway passwords for local test copies of the database. Don't reuse a real password anywhere in this project.

## 3. What to look at, page by page

| Page | What it does | Who | Real data or placeholder |
|---|---|---|---|
| **Login** (`login.php`) | Checks the username and password against the `Users` table. Wrong details and disallowed roles get the same error. The password is sent by POST, never in the address.| Everyone | Real |
| **Dashboard** (`index.php`) | Four count tiles, a bar chart of one protein's average level per cancer type, recent predictions, prediction results, recent patients, and (researchers and admins) top influence. Choosing a protein from the dropdown updates the chart without reloading the page | Researchers & Oncologists | Real. Prediction tables will say "No predictions have been run yet" until predictions exist. |
| **Patients** (`patients.php`) | Search by name or ID and filter by cancer type, stage and sex, 15 per page. Results update as you type or change a filter, without reloading the page | Researchers & Oncologists | Real |
| **Patient detail** (`patient.php?id=...`) | Profile and photo, latest diagnosis, latest prediction with the feedback users gave it, all samples (select a sample ID to switch), a **Mutation** card for the selected sample, and all 39 biomarkers compared with the cancer-free average. Buttons: **Add a diagnosis**, **Bulk TSV upload**, and a **Predict** link for each sample. | Researchers & Oncologists | Real |
| **Add a patient** (`add_patient.php`) | Creates a new patient record with an optional photo (JPEG, PNG or WebP, up to 2MB), then opens their page. | Researchers & Oncologists | Real. It writes to your local database. |
| **Add a diagnosis** (`add_diagnosis.php`) | Adds a diagnosis to a patient: cancer type, stage, date, status, histopathology and treatment, optionally linked to that patient's samples. | Researchers & Oncologists | Real |
| **Samples** (`samples.php`) | Save one sample by entering its 39 biomarkers or uploading a single-sample CSV with optional mutation fields (gene, type, protein, coding and genomic change, chromosome, allele frequency). Saving creates a database `Sample_ID` and opens Predictions with that ID selected. | Researchers & Oncologists | Real |
| **Bulk upload** (`upload_sample.php`) | Saves up to 200 samples for one patient from a TSV file, with optional mutation columns. A template can be downloaded. | Researchers & Oncologists | Real |
| **Predictions** (`predict.php`) | Runs the FastAPI model on a saved sample, shows the scores and lets you give feedback. | Researchers & Oncologists | Real. Needs the FastAPI service and the model files. |
| **Biomarkers** (`biomarkers.php`) | Search the 39 proteins as you type and compare average levels by diagnosis. Purple shading marks cancer averages more than 1.5 times the cancer-free average. | Researchers & Oncologists | Real |
| **Trends** (`trends.php`) | Tick genes to see how many samples carry a mutation in each, as a chart and a table split by diagnosis. | Researchers & Admins | Real |
| **Training** (`training.php`) | Explains the classifier, parameter, feature-selection choices with reported comparisons. | Researchers only | Precomputed summaries |
| **Model performance** (`model.php`) | ROC curve, confusion matrix, AUC, precision, recall, accuracy and F1 for each model, with a comparison table. Test-set results only. | Researchers & Oncologists | Precomputed test results and figures |
| **About** (`about.php`) | What a liquid biopsy is, what the model uses, how to use the portal and how to read a result. | Researchers & Oncologists | Text |

## 4. Common workflows

### Find a patient

1. Sign in and open **Patients**.
2. Type part of a name or an ID, or use the cancer type, stage and sex filters. The list updates as you go.
3. Open a result to see the profile, diagnosis, samples, mutation, biomarkers, and latest prediction.
4. If the patient has multiple samples, select the relevant `Sample_ID` on the patient page.

### Add a patient

1. Open **Patients**, then choose the add-patient action.
2. Enter first name, last name, date of birth, sex, and race. Country and photo are optional. A photo must be a JPEG, PNG or WebP image of up to 2 MB.
3. Save. The portal opens the new patient's page; use that patient ID when adding a sample.

### Add a diagnosis

1. Open the patient's page and choose Add diagnosis.
2. Pick the cancer type, stage, date and status, and add histopathology and treatment if you have them.
3. Tick the samples this diagnosis is based on (optional; only that patient's samples are listed).
4. Save. The diagnosis appears on the patient's page.

### Save a sample, run a prediction, and give feedback

1. Open **Samples** and enter an existing patient's ID.
2. Enter the collection date and omega score, then the 39 biomarker measurements. The sample code is an optional external label; the database creates the Sample_ID used for predictions.
3. Optionally fill in the Mutation section. If you fill in any mutation field, the gene is required. Mutant allele frequency is a percentage from 0 to 100.
4. Instead of typing 39 values, you can upload a single-sample CSV: download the template, fill in the Value column (one biomarker per row), and upload it. The file must be a plain comma-separated .csv that starts with the line Biomarker,Value. If you edit it in Numbers or Excel, export it as CSV and untick Include table names; or edit it in a text editor.
5. Choose **Save sample**. The portal creates a `Sample_ID` and opens **Predictions** with it filled in. You can also start a prediction from the sample's **Predict** link on the patient's page.
6. Confirm the sample details, then choose **Run prediction**. Review the scores.
7. Give feedback: **Correct**, **Incorrect**, or **Unsure**. A suggested cancer type and a comment of up to 2,000 characters are optional. Each user can give one response per prediction. Feedback appears on the patient's page under the latest prediction.

To import several samples for one patient, open that patient's page and choose **Bulk TSV upload**. Download the template, add one row per sample (up to 200), and upload it. The mutation columns are optional.

The model supports the **Female** and **Male** sex categories. A patient saved with **Other** can be recorded but **_cannot be used for a prediction_**.

### Explore trends and results

- **Trends** (researchers and admins): tick genes and press **Update chart**. A sample linked to more than one diagnosis is counted under each, so diagnosis columns can add up to more than the unique sample total. Samples with no linked diagnosis appear as "No diagnosis". *A mutation does not mean cancer: some cancer-free samples carry mutations too.*
- **Model performance** shows precomputed test-set metrics and figures; they are not calculated from the patient currently open.
- **Biomarkers** lets you search the protein and compare average levels by diagnosis.
- **Trends** reads mutation genes from saved samples and groups them by linked diagnosis. A sample linked to multiple diagnoses is counted in each diagnosis group, so diagnosis totals can exceed the unique sample total. It is available to researchers and admins.
- Predictions are research estimates, not diagnoses. This is a university demonstration project and must not be used for real medical decisions. Do not enter real patient information.
- The model results are precomputed on a held-out split of the CancerSEEK source cohort. Some cancer-specific test groups are small, and the portal's synthetic patient records are not the held-out evaluation cohort. The displayed results do not establish clinical reliability or performance on new populations; there is no external validation shown here.


## 5. Quick checks and troubleshooting

- Open `http://127.0.0.1:3000/patients.php` while signed out. It should send you to the login page.
- Sign in as `oncologist1` and type `http://127.0.0.1:3000/trends.php` into the address bar. It should be blocked.
- Add a patient, then find them in the Patients list.
- Shrink the browser window. The sidebar should turn into a Menu button.
- On **Patients**, type part of a surname. The list should update without the page reloading.
- Open a patient, then check the **Mutation** card shows either a mutation or "No mutation recorded".
- Sign in as `researcher1` and open **Trends**. Tick and untick genes and press **Update chart**.

| Problem | Check |
|---|---|
| Login is rejected | Confirm the SQL data import completed and use one of the local test accounts above. |
| A patient or sample is not found | Check the generated patient ID or `Sample_ID`; the optional sample code is not the prediction ID. Use the **Predict** link beside the sample to avoid entering the ID manually. |
| The sample cannot be saved | Check that the patient exists, the collection date is valid, and all required biomarker fields contain numeric, non-negative values. |
| Prediction cannot run | Start FastAPI and check `/api/health` and `/api/health/database`. Confirm the model files exist under the configured `MODEL_PATH`. |
| The API reports invalid sample data | Check that all 39 measurements were saved and that the patient's race and sex values are supported by the model. |
| MySQL or model service is unavailable | Check that MySQL is running and that the `.env` database settings and `MODEL_PATH` are correct. |
| The single-sample CSV is rejected | Save it as a plain comma-separated `.csv`, starting with the line `Biomarker,Value`, with one biomarker per row and a number in every Value cell. A line above the header (for example a table name added by Numbers) breaks it. |
| A photo is rejected | Use a JPEG, PNG or WebP image of up to 2 MB and 6000 by 6000 pixels. |
| Mutant allele frequency is rejected | Enter a percentage between 0 and 100. |

## 6. Known limitations

- A single-sample CSV import needs exactly one value for each of the 39 biomarkers, in the two-column template layout (Biomarker, Value). The older one-row layout with 39 headers still works. Patient-page bulk TSV upload is limited to 200 rows per request.
- A sample holds one mutation. A separate mutations table would be needed for several.
- Model performance and Training show precomputed results; training-set metrics are not shown.
- The audit log records what happened, not the values changed, and does not yet record access-denied page loads.
- The portal runs over plain HTTP on a local computer. A real deployment would need HTTPS.
- There are no patient logins, by design
