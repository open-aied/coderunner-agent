"""Tests for the X-CRA-Token shared-secret check (docs/lti-1.3-integration.md §6.4 H5)."""
from __future__ import annotations

import os
import sys
import tempfile

_tmp = tempfile.NamedTemporaryFile(suffix=".db", delete=False)
_tmp.close()
os.environ.setdefault("SQLITE_PATH", _tmp.name)

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))

import httpx
import pytest
import pytest_asyncio

from database import init_db
from main import app

SECRET = "test-secret-value"


@pytest_asyncio.fixture(autouse=True)
async def setup_db():
    await init_db()
    yield


@pytest.fixture
def client():
    transport = httpx.ASGITransport(app=app)
    return httpx.AsyncClient(transport=transport, base_url="http://test")


@pytest.fixture
def with_secret(monkeypatch):
    monkeypatch.setenv("AGENT_SHARED_SECRET", SECRET)


PROTECTED = [
    ("GET", "/api/v1/analytics/overview"),
    ("GET", "/api/v1/export/raw"),
    ("GET", "/api/v1/logs"),
    ("POST", "/api/v1/feedback"),
    ("PATCH", "/api/v1/interactions/1/rating"),
]


@pytest.mark.asyncio
@pytest.mark.parametrize("method,path", PROTECTED)
async def test_missing_token_rejected(with_secret, client, method, path):
    async with client:
        resp = await client.request(method, path, json={})
    assert resp.status_code == 401


@pytest.mark.asyncio
async def test_wrong_token_rejected(with_secret, client):
    async with client:
        resp = await client.get("/api/v1/analytics/overview", headers={"X-CRA-Token": "nope"})
    assert resp.status_code == 401


@pytest.mark.asyncio
async def test_correct_token_accepted(with_secret, client):
    async with client:
        resp = await client.get("/api/v1/analytics/overview", headers={"X-CRA-Token": SECRET})
    assert resp.status_code == 200


@pytest.mark.asyncio
async def test_health_needs_no_token(with_secret, client):
    async with client:
        resp = await client.get("/health")
    assert resp.status_code == 200


@pytest.mark.asyncio
async def test_no_secret_configured_allows_requests(monkeypatch, client):
    monkeypatch.delenv("AGENT_SHARED_SECRET", raising=False)
    async with client:
        resp = await client.get("/api/v1/analytics/overview")
    assert resp.status_code == 200
