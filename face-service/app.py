"""Face embedding microservice.

Stateless service that detects the largest face in an uploaded image and returns
its embedding vector (and bounding box). All persistence, matching and search is
handled by the PHP backend; this service only does the ML work.
"""
from __future__ import annotations

import io
import os
from typing import Optional

import numpy as np
from fastapi import FastAPI, File, HTTPException, UploadFile
from fastapi.middleware.cors import CORSMiddleware
from PIL import Image

try:
    from insightface.app import FaceAnalysis
except Exception as exc:  # pragma: no cover - import guard for clearer errors
    raise RuntimeError(
        "insightface is required. Install dependencies from requirements.txt"
    ) from exc

MODEL_NAME = os.getenv("INSIGHTFACE_MODEL", "buffalo_l")
DET_SIZE = int(os.getenv("DET_SIZE", "640"))

app = FastAPI(title="Face Embedding Service", version="1.0.0")
app.add_middleware(
    CORSMiddleware,
    allow_origins=["*"],
    allow_methods=["*"],
    allow_headers=["*"],
)

_face_app: Optional[FaceAnalysis] = None


def get_face_app() -> FaceAnalysis:
    """Lazily initialise the InsightFace model (CPU by default)."""
    global _face_app
    if _face_app is None:
        fa = FaceAnalysis(name=MODEL_NAME, providers=["CPUExecutionProvider"])
        fa.prepare(ctx_id=-1, det_size=(DET_SIZE, DET_SIZE))
        _face_app = fa
    return _face_app


def _read_image(data: bytes) -> np.ndarray:
    try:
        img = Image.open(io.BytesIO(data)).convert("RGB")
    except Exception as exc:
        raise HTTPException(status_code=400, detail="Invalid image file") from exc
    # InsightFace expects BGR (OpenCV ordering).
    return np.array(img)[:, :, ::-1]


@app.on_event("startup")
def _warmup() -> None:
    # Load the model at startup so the first request isn't slow.
    get_face_app()


@app.get("/health")
def health() -> dict:
    return {"status": "ok", "model": MODEL_NAME}


@app.post("/embed")
async def embed(file: UploadFile = File(...)) -> dict:
    """Return the embedding of the most prominent face in the image.

    Response:
        {
          "found": bool,
          "count": int,            # total faces detected
          "embedding": [float...], # only when found
          "bbox": [x1,y1,x2,y2],   # only when found
          "det_score": float       # detector confidence
        }
    """
    data = await file.read()
    if not data:
        raise HTTPException(status_code=400, detail="Empty file")

    img = _read_image(data)
    faces = get_face_app().get(img)
    if not faces:
        return {"found": False, "count": 0}

    # Pick the largest face by bounding-box area.
    def area(f) -> float:
        x1, y1, x2, y2 = f.bbox
        return float((x2 - x1) * (y2 - y1))

    face = max(faces, key=area)
    emb = face.normed_embedding  # L2-normalised, ready for cosine similarity
    return {
        "found": True,
        "count": len(faces),
        "embedding": [float(x) for x in emb.tolist()],
        "bbox": [float(x) for x in face.bbox.tolist()],
        "det_score": float(face.det_score),
    }
