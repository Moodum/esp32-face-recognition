FROM python:3.11-slim

# Build + runtime libs required by opencv / insightface.
# insightface and stringzilla are built from source, so a C/C++ toolchain is needed.
RUN apt-get update && apt-get install -y --no-install-recommends \
    build-essential cmake \
    libglib2.0-0 libgl1 libgomp1 \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app

# numpy + Cython must be present before building the insightface sdist.
COPY requirements.txt .
RUN pip install --no-cache-dir "numpy==1.26.4" "Cython>=0.29" \
    && pip install --no-cache-dir -r requirements.txt

COPY app.py .

# Pre-download the model into the image so the container starts fast offline.
RUN python -c "from insightface.app import FaceAnalysis; \
    fa=FaceAnalysis(name='buffalo_l', providers=['CPUExecutionProvider']); \
    fa.prepare(ctx_id=-1, det_size=(640,640))"

EXPOSE 8000
CMD ["uvicorn", "app:app", "--host", "0.0.0.0", "--port", "8000"]
