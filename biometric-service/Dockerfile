FROM maven:3.9-eclipse-temurin-17 AS jvm
WORKDIR /build
COPY java/pom.xml ./
RUN mvn -q -B dependency:copy-dependencies -DoutputDirectory=/build/lib
COPY java/SafisWorker.java ./
RUN mkdir classes && javac -cp "lib/*" -d classes SafisWorker.java

FROM python:3.10-slim-bookworm AS runtime
ARG INSTALL_TESTS=1

RUN apt-get update \
 && apt-get install -y --no-install-recommends openjdk-17-jre-headless libgl1 libglib2.0-0 \
 && rm -rf /var/lib/apt/lists/* \
 && useradd --system --uid 10001 --no-create-home biometric

WORKDIR /opt/biometric
COPY requirements.txt requirements-dev.txt ./
RUN pip install --no-cache-dir -r requirements.txt \
 && if [ "$INSTALL_TESTS" = "1" ]; then pip install --no-cache-dir -r requirements-dev.txt; fi

COPY --from=jvm /build/lib /opt/biometric/java/lib
COPY --from=jvm /build/classes /opt/biometric/java/classes

RUN python -c "from iris import IRISPipeline; IRISPipeline()" \
 && IRIS_ASSETS="$(python -c 'import iris, os; print(os.path.join(os.path.dirname(iris.__file__), "nodes", "segmentation", "assets"))')" \
 && echo "iris model files:" && find "$IRIS_ASSETS" -name '*.onnx' -exec sha256sum {} \; \
 && find "$IRIS_ASSETS" -name '*.onnx' | grep -q . \
 && chmod -R a+rX "$IRIS_ASSETS"

COPY app ./app
COPY tests ./tests

ENV HF_HUB_OFFLINE=1 \
    MPLCONFIGDIR=/tmp/matplotlib \
    PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    BIOMETRIC_JAVA_CP=/opt/biometric/java/classes:/opt/biometric/java/lib/*

USER biometric
EXPOSE 8080
CMD ["python", "-m", "app.server"]
