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
| **Patient detail** (`patient.php?id=...`) | Profile, latest diagnosis, latest prediction, all samples (select a sample ID to switch), and all 39 biomarkers compared with the cancer-free average. Each saved sample has a direct prediction link. | Real |
| **Add a patient** (`add_patient.php`) | Creates a new patient record, then opens their page. Try leaving fields empty to see the checks. | Real. It writes to your local database. |
| **Samples** (`samples.php`) | Save one sample by entering its 39 biomarkers or uploading a single-row CSV. Saving creates a database `Sample_ID` and opens Predictions with that ID selected. | Real |
| **Predictions** (`predict.php`) | Run the FastAPI model on an already saved sample by entering its `Sample_ID` or using a direct link from a patient or upload result. Review scores, see the patient's sample details, and submit feedback. | Real. Requires the FastAPI service and configured model files. |
| **Biomarkers** (`biomarkers.php`) | Search the 39 proteins and compare average levels by diagnosis. Purple shading marks cancer averages more than 1.5 times the cancer-free average; select a protein to chart it on the dashboard. | Real |
| **Trends** (`trends.php`) (researchers and admins) | Reserved for trends over time and between cancer types. Oncologists do not have access. | Placeholder |
| **Training** (`training.php`) (researchers and admins) | Explains classifier, parameter, augmentation and feature-selection choices with reported comparisons and current test settings. | Precomputed selection summaries |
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

1. Open **Samples** and enter an existing patient's ID.
2. Enter the required collection date and omega score, and the 39 biomarker measurements. The optional sample code is an external identifier; the database-generated `Sample_ID` is what the prediction service uses.
3. Or download the single-sample CSV template and upload one row of measurements. To import multiple samples for one patient, open that patient's page and choose **Bulk TSV upload**.
4. Choose **Save sample**. The portal creates a `Sample_ID` and opens **Predictions** with that ID filled in. You can also start a prediction from the sample's **Predict** link on the patient's page or after a bulk upload.
5. Confirm the sample details, then choose **Run prediction**. Review the scores and patient/sample link.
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
| A patient or sample is not found | Check the generated patient ID or `Sample_ID`; the optional sample code is not the prediction ID. Use the **Predict** link beside the sample to avoid entering the ID manually. |
| The sample cannot be saved | Check that the patient exists, the collection date is valid, and all required biomarker fields contain numeric, non-negative values. |
| Prediction cannot run | Start FastAPI and check `/api/health` and `/api/health/database`. Confirm the model files exist under the configured `MODEL_PATH`. |
| The API reports invalid sample data | Check that all 39 measurements were saved and that the patient's race and sex values are supported by the model. |
| MySQL or model service is unavailable | Check that MySQL is running and that the `.env` database settings and `MODEL_PATH` are correct. |

## 6. Known limitations

- The Samples page's CSV import requires exactly one sample row and one column per biomarker, using the downloadable template's headers. Each header includes the protein's unit; enter numeric values in those units. The same measurements can instead be entered in the form. Patient-page bulk TSV upload is limited to 200 rows per request.
- Model performance shows precomputed test-set results; training-set metrics are not available on the page.
- There is no JavaScript or AJAX yet. The dashboard dropdown reloads the page.
- There is no way to add a diagnosis from the website yet.
