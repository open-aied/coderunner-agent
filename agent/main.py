import os
from contextlib import asynccontextmanager
from fastapi import Depends, FastAPI
from fastapi.middleware.cors import CORSMiddleware
from dotenv import load_dotenv

load_dotenv()

from auth import require_token, warn_if_open
from database import init_db
from routers.feedback import router as feedback_router
from routers.analytics import router as analytics_router
from routers.export import router as export_router


@asynccontextmanager
async def lifespan(app: FastAPI):
    await init_db()
    warn_if_open()
    yield


app = FastAPI(
    title="CodeRunner Agent",
    description="LLM-based SRL feedback for programming education",
    version="0.1.0",
    lifespan=lifespan,
)

cors_origins = os.getenv("CORS_ORIGINS", "*").split(",")
app.add_middleware(
    CORSMiddleware,
    allow_origins=cors_origins,
    allow_credentials=True,
    allow_methods=["*"],
    allow_headers=["*"],
)

# Every API route needs the shared secret; /health stays open for container health checks.
protected = [Depends(require_token)]
app.include_router(feedback_router, dependencies=protected)
app.include_router(analytics_router, dependencies=protected)
app.include_router(export_router, dependencies=protected)


@app.get("/health")
async def health():
    return {"status": "ok"}
