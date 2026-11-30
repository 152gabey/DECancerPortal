# DECancer Portal and Research Pipelines

DECancer Portal is a local demonstration application for storing synthetic
patient and blood-sample data, running saved samples through the project's
CancerSEEK-based models, and reviewing predictions. The portal consists of a
PHP frontend, a MySQL database, a FastAPI prediction service, and trained
model files. The repository also contains the research pipelines used for
model development.

This is a university research project, not a diagnostic tool. Use synthetic
data only; do not enter real patient information or use predictions for
medical decisions.

## Repository map

| Path | Purpose |
|---|---|
| `frontend/` | PHP portal, shared page helpers, styles, and the staff user manual |
| `backend/app/` | FastAPI endpoints and saved-sample prediction workflow |
| `database/` | MySQL schema, seed data, optional demo predictions, migrations, and database checker |
| `Results/test/` | Trained model artifacts used by the local prediction service |
| `cancerseek_data/` | CancerSEEK input tables for the research pipeline |
| `src/`, `main_cancerseek.py` | Research and model-training code |
| `docs/` | Model workflow, integration, CLI, and verification guides |

## Run the portal locally

### Requirements

- MySQL 8.0.16 or newer
- Python 3.12 (the version verified for this project) and the packages in `requirements.txt`
- PHP 8 with the `pdo_mysql` and `curl` extensions
- The trained model files under `Results/test/`

### 1. Configure the environment

From the repository root, create a local environment file and set the database
credentials:

```sh
cp .env.example .env
```

Set `MYSQL_HOST`, `MYSQL_PORT`, `MYSQL_DATABASE`, `MYSQL_USER`,
`MYSQL_PASSWORD`, and `MODEL_PATH`. Keep `.env` private; it contains local
credentials and should not be committed.

### 2. Create and populate the database

Run these commands from the repository root, entering your MySQL password when
prompted:

```sh
mysql -h 127.0.0.1 -u root -p < database/00_init_database_v1.sql
mysql -h 127.0.0.1 -u root -p decancer_portal < database/01_data_import_v1.sql
```

**The initialization script drops and recreates `decancer_portal`. Run it only
for a fresh or disposable database.**

Optionally load precomputed demo predictions:

```sh
mysql -h 127.0.0.1 -u root -p decancer_portal < database/03_import_predictions.sql
```

That script replaces the prediction rows and cascades deletion to their scores
and feedback. Skip it if those records must be preserved; the portal can create
new predictions without this import.

The checker verifies the imported cohort and relationships, runs the read-only
SQL examples, and exercises transaction and constraint behavior. It rolls back
all test writes. `database/02_test_data_v1.sql` is a manual query gallery; its
last section contains intentionally invalid statements and should not be run as
one batch. See the [database guide](database/README.md) for migration steps,
schema details, expected seed counts, and checker behavior.

### 3. Install Python dependencies

```sh
python3.12 -m venv .venv
source .venv/bin/activate
python -m pip install --upgrade pip
pip install -r requirements.txt
```

On Windows, activate the environment with `.venv\Scripts\activate`.

## Verify the project

After installing the Python requirements, run the automated API and database
checks from the repository root:

```sh
python -m pytest -q
python database/check_database.py
```

The database checker needs permission to perform temporary writes, all of
which it rolls back. See the [test report](docs/test_report.md) for the most
recent outcomes and the limits of the current test coverage.

### 4. Start the prediction API

In a terminal at the repository root, with the virtual environment active:

```sh
uvicorn backend.app.main:app --reload
```

The API listens at <http://127.0.0.1:8000>. Check
[/api/health](http://127.0.0.1:8000/api/health) for liveness and
[/api/health/database](http://127.0.0.1:8000/api/health/database) for MySQL
connectivity.

### 5. Start the PHP portal

In a second terminal, from the repository root:

```sh
php -S 127.0.0.1:3000 -t frontend
```

Open <http://127.0.0.1:3000/login.php>. The PHP process uses
`PREDICTION_API_URL`, defaulting to `http://127.0.0.1:8000`. The local demo
accounts and portal walkthrough are in the [frontend user manual](frontend/FRONTEND_README.md).

### Seeded test accounts

These accounts are created by `database/01_data_import_v1.sql` for local demos:

| Username | Role | Password |
|---|---|---|
| `researcher1` | Researcher | `TestPassword123` |
| `oncologist1` | Oncologist | `TestPassword123` |

Use these credentials only with a local demo database. Do not reuse them or
expose the seeded accounts on a public network.

## Further documentation

| Guide | What it covers |
|---|---|
| [Database guide](database/README.md) | Schema and relationships, normalization, installation, migrations, seed data, and `check_database.py` |
| [Frontend user manual](frontend/FRONTEND_README.md) | Login, roles, patient/sample workflows, predictions, feedback, and troubleshooting |
| [Model integration](docs/model_integration.md) | PHP-to-FastAPI request flow, feature preparation, model loading, and persistence |
| [Model pipeline](docs/model_pipeline.md) | CancerSEEK data preparation, training, evaluation, and model artifacts |
| [Prediction CLI](docs/predict_cancer_cli.md) | Batch prediction command, configuration, outputs, and troubleshooting |
| [Test report](docs/test_report.md) | Latest API, database, and PHP verification results and limitations |
| [Project report](Report/DECancer_Portal_Report.md) | Project architecture, design decisions, evaluation, and team contributions |

## CancerSEEK

The CancerSEEK source tables are in `cancerseek_data/`. Hyperparameter sets
are represented as tuples, for example:

```py
params = (("name", (value1, value2, value3)),)
```

The workflow in `main_cancerseek.py` has three stages: recursive feature
elimination, hyperparameter optimization, and a final run without feature
elimination that creates model and figure artifacts. Each stage uses different
configuration options in the script. Set the options for the stage you want,
then run:

```sh
python main_cancerseek.py
```

See the [model pipeline guide](docs/model_pipeline.md) for the workflow,
training details, and evaluation results. The separate
[`predict_cancer.py`](docs/predict_cancer_cli.md) command runs batch predictions
with configured sample data and model artifacts.
