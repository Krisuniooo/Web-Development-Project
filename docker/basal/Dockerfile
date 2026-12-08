# basal-serve: the moderation model on the CPU, in one process through llama.cpp
FROM python:3.12-slim

# the versions from the test in docs/models.md; torch in the CPU build, without CUDA
RUN pip install --no-cache-dir torch==2.15.0 --index-url https://download.pytorch.org/whl/cpu \
    && pip install --no-cache-dir llama-cpp-python==0.3.36 --only-binary llama-cpp-python \
        --extra-index-url https://abetlen.github.io/llama-cpp-python/whl/cpu \
    && pip install --no-cache-dir "basal @ https://github.com/rkinas/basal/archive/refs/tags/v2.4.1.tar.gz"

# sh cannot run CRLF line endings, which a Windows checkout made before .gitattributes may still have
COPY docker/basal/entrypoint.sh /usr/local/bin/basal-entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/basal-entrypoint.sh && chmod +x /usr/local/bin/basal-entrypoint.sh

ENV BASAL_DEVICE=cpu

CMD ["/usr/local/bin/basal-entrypoint.sh"]
