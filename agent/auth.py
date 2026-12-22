"""Shared-secret check between Moodle and the Agent API.

Moodle (local_coderunner_agent/api.php) is the only intended caller. It sends the
secret from AGENT_SHARED_SECRET in the X-CRA-Token header. Browsers never see it.
See docs/lti-1.3-integration.md §6.4 (H5).
"""
from __future__ import annotations

import hmac
import logging
import os
from typing import Optional

from fastapi import Header, HTTPException

logger = logging.getLogger(__name__)

TOKEN_HEADER = "X-CRA-Token"


def shared_secret() -> str:
    """Read at call time so tests (and restarts with a new .env) pick up changes."""
    return os.getenv("AGENT_SHARED_SECRET", "").strip()


def warn_if_open() -> None:
    if not shared_secret():
        logger.warning(
            "AGENT_SHARED_SECRET is not set: the Agent API accepts requests without %s. "
            "Set it in .env for any shared or production deployment.",
            TOKEN_HEADER,
        )


async def require_token(x_cra_token: Optional[str] = Header(default=None)) -> None:
    secret = shared_secret()
    if not secret:
        return
    if not x_cra_token or not hmac.compare_digest(x_cra_token.encode(), secret.encode()):
        raise HTTPException(status_code=401, detail=f"Missing or invalid {TOKEN_HEADER}")
