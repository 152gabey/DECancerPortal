from typing import NoReturn

import pytest
from fastapi import HTTPException
from mysql.connector import Error as MySQLError

from backend.app import main
from backend.app.run_prediction import InvalidSampleError


@pytest.mark.parametrize(
    ("failure", "status_code", "detail"),
    [
        (
            LookupError("missing sample"),
            404,
            "No saved sample was found with that Sample_ID. Check the ID and try again.",
        ),
        (
            InvalidSampleError("incomplete sample"),
            422,
            "This sample is missing required biomarker data or has unsupported race/sex values. "
            "Check the sample record and try again.",
        ),
        (
            MySQLError("private database detail"),
            503,
            "The prediction service could not read or save the sample data. Please try again later.",
        ),
        (
            FileNotFoundError("missing model"),
            503,
            "Prediction models are unavailable. Please contact the administrator.",
        ),
        (
            RuntimeError("unexpected failure"),
            500,
            "The prediction could not be completed. Please try again later.",
        ),
    ],
)
def test_predict_saved_sample_maps_failures_to_http_responses(
    monkeypatch: pytest.MonkeyPatch,
    failure: Exception,
    status_code: int,
    detail: str,
) -> None:
    def fail_prediction(sample_id: int) -> NoReturn:
        assert sample_id == 123
        raise failure

    monkeypatch.setattr(main, "run_prediction", fail_prediction)

    with pytest.raises(HTTPException) as error:
        main.predict_saved_sample(123)

    assert error.value.status_code == status_code
    assert error.value.detail == detail
    assert "private database detail" not in error.value.detail


def test_predict_saved_sample_returns_prediction(monkeypatch: pytest.MonkeyPatch) -> None:
    expected = {"prediction_id": 456, "sample_id": 123}

    def return_prediction(sample_id: int) -> dict[str, int]:
        assert sample_id == 123
        return expected

    monkeypatch.setattr(main, "run_prediction", return_prediction)

    assert main.predict_saved_sample(123) == expected


def test_liveness_check_does_not_require_database(monkeypatch: pytest.MonkeyPatch) -> None:
    def fail_connection() -> NoReturn:
        raise AssertionError("Liveness must not connect to MySQL")

    monkeypatch.setattr(main, "create_connection", fail_connection)

    assert main.health()["status"] == "ok"


def test_database_health_closes_successful_connection(monkeypatch: pytest.MonkeyPatch) -> None:
    class Connection:
        closed = False

        def close(self) -> None:
            self.closed = True

    connection = Connection()
    monkeypatch.setattr(main, "create_connection", lambda: connection)

    assert main.database_health()["status"] == "ok"
    assert connection.closed


def test_database_health_reports_unavailable_database(
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    def fail_connection() -> NoReturn:
        raise MySQLError("private database detail")

    monkeypatch.setattr(main, "create_connection", fail_connection)

    with pytest.raises(HTTPException) as error:
        main.database_health()

    assert error.value.status_code == 503
