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

| Page | What it does | Real data or placeholder |
|---|---|---|
| **Login** (`login.php`) | Checks the username and password against the `Users` table. Wrong details and disallowed roles get the same error. | Real |
| **Dashboard** (`index.php`) | Four count tiles, a bar chart of one protein's average level per cancer type (pick a protein and press *Show*), recent predictions, prediction results, recent patients, and (researchers and admins) top influence. | Real. Prediction tables will say "No predictions have been run yet" until predictions exist. |
| **Patients** (`patients.php`) | Search by name or ID, filter by cancer type, stage and sex, 15 per page. | Real |
| **Patient detail** (`patient.php?id=...`) | Profile, latest diagnosis, latest prediction, all samples (select a sample ID to switch), and all 39 biomarkers compared with the cancer-free average. Sample ID is shown separately from the optional sample code. Includes a tab-delimited bulk sample upload; each row needs a collection date and all 39 biomarker values. Age at collection is derived from date of birth and collection date. | Real |
| **Add a patient** (`add_patient.php`) | Creates a new patient record, then opens their page. Try leaving fields empty to see the checks. | Real. It writes to your local database. |
| **Predict** (`predict.php`) | Enter or import one sample's 39 biomarker measurements for an existing patient, provide its required collection date, and optionally provide an external sample code. Age at collection is calculated from the patient's date of birth and the collection date. Save the sample first, then enter its generated `Sample_ID` in the separate prediction form. Results, a link to the patient's details for that sample, and prediction feedback appear beside the saved-sample form. CSV template headers include units. | Real. Requires the FastAPI service and configured model files. |
| **Biomarkers** (`biomarkers.php`) | Search the 39 proteins and compare average levels by diagnosis. Purple shading marks cancer averages more than 1.5 times the cancer-free average; select a protein to chart it on the dashboard. | Real |
| **Trends** (`trends.php`) (researchers and admins) | Reserved for trends over time and between cancer types. Oncologists do not have access. | Placeholder |
| **Model performance** (`model.php`) | Select a cancer model to view its test-set ROC curve, confusion matrix, AUC, precision, recall, accuracy and F1 score, with a comparison table for all models. Training-set metrics are not shown. | Precomputed test results and figures |
| **About** (`about.php`) | What a liquid biopsy is, what the model uses, how to use the portal and how to read a result. | Text |

## 4. Common workflows

### Find a patient

1. Sign in and open **Patients**.
2. Search by patient name or ID, or use the available cancer type, stage, and sex filters.
3. Open a result to view its profile, diagnosis, samples, biomarkers, and latest prediction.
4. If the patient has multiple samples, select the relevant `Sample_ID` on the patient page.

### Add a patient

1. Open **Patients**, then choose the add-patient action.
2. Enter first name, last name, date of birth, sex, and race. Country is optional.
3. Save the record. The portal opens the new patient's detail page; use its generated patient ID when adding a sample.

### Save a sample, run a prediction, and give feedback

1. Open **Predict** and select an existing patient.
2. Enter the required collection date and omega score, and the 39 biomarker measurements. The optional sample code is an external identifier; the database-generated `Sample_ID` is what the prediction service uses.
3. Alternatively, download the CSV template and upload one sample row. Keep all 39 biomarker headers, include one numeric value per header, and do not add a second non-empty sample row. The upload limit is 1 MB.
4. Choose **Save sample**. Note the generated `Sample_ID`.
5. In the separate **Run prediction** form, enter that ID and submit. Review the saved prediction and its link back to the patient's sample.
6. Submit one feedback response for the prediction: **Correct**, **Incorrect**, or **Unsure**. A suggested cancer type and a comment of up to 2,000 characters are optional.

Feedback is limited to one response per signed-in user for each prediction.
The model currently supports the **Female** and **Male** sex categories; a patient
saved with **Other** can be recorded but cannot be used for a prediction.

### Interpret and explore results

- **Model performance** displays precomputed test-set metrics and figures; they are not generated from the patient currently open.
- **Biomarkers** lets you search protein biomarkers and compare average levels by diagnosis.
- **Trends** is currently a placeholder, and is available to researchers only.
- Predictions are research estimates, not diagnoses. This is a university demonstration project and must not be used for real medical decisions. Do not enter real patient information.

## 5. Quick checks and troubleshooting

- Open `http://127.0.0.1:3000/patients.php` while signed out. It should send you to the login page.
- Sign in as `oncologist1` and type `http://127.0.0.1:3000/trends.php` into the address bar. It should be blocked.
- Add a patient, then find them in the Patients list.
- Shrink the browser window. The sidebar should turn into a Menu button.

| Problem | Check |
|---|---|
| Login is rejected | Confirm the SQL data import completed and use one of the local test accounts above. |
| A patient or sample is not found | Check the generated patient ID or `Sample_ID`; the optional sample code is not the prediction ID. |
| The sample cannot be saved | Check that the patient exists, the collection date is valid, and all required biomarker fields contain numeric, non-negative values. |
| Prediction cannot run | Start FastAPI and check `/api/health` and `/api/health/database`. Confirm the model files exist under the configured `MODEL_PATH`. |
| The API reports invalid sample data | Check that all 39 measurements were saved and that the patient's race and sex values are supported by the model. |
| MySQL or model service is unavailable | Check that MySQL is running and that the `.env` database settings and `MODEL_PATH` are correct. |

## 6. Known limitations

- The Predict page's CSV import requires exactly one sample row and one column per biomarker, using the downloadable template's headers. Each header includes the protein's unit; enter numeric values in those units. The same measurements can instead be entered in the form.
- Model performance shows precomputed test-set results; training-set metrics are not available on the page.
- There is no JavaScript or AJAX yet. The dashboard dropdown reloads the page.
- There is no way to add a diagnosis from the website yet.
