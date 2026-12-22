"""Shared test setup."""
from __future__ import annotations

import pytest


@pytest.fixture(autouse=True)
def _no_shared_secret(monkeypatch):
    """Run every test with the X-CRA-Token check off.

    main.py calls load_dotenv(), so a developer's .env with AGENT_SHARED_SECRET would
    otherwise make every API test fail with 401. auth.shared_secret() reads the variable
    per request, so clearing it here is enough. Tests that need the check on set it
    themselves (see the with_secret fixture in test_auth.py).
    """
    monkeypatch.delenv("AGENT_SHARED_SECRET", raising=False)
