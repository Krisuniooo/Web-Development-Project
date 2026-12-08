// In-page bug report modal dialog and client-side screenshot validation.
(() => {
    const dialog = document.getElementById("bug-report-dialog");
    const openButtons = document.querySelectorAll("[data-bug-open]");
    if (!(dialog instanceof HTMLDialogElement) || openButtons.length === 0) {
        return;
    }

    const form = dialog.querySelector(".bugs-form");
    const titleInput = dialog.querySelector("#bug-title");
    const fileInput = dialog.querySelector(".bugs-upload--input");
    const fileMeta = dialog.querySelector("[data-file-meta]");
    const fileNameEl = dialog.querySelector("[data-file-name]");
    const fileClearBtn = dialog.querySelector("[data-file-clear]");
    const fileErrorEl = dialog.querySelector("[data-file-error]");
    const submitBtn = dialog.querySelector("[data-bug-submit]");

    if (
        !(form instanceof HTMLFormElement) ||
        !(fileInput instanceof HTMLInputElement) ||
        !fileMeta ||
        !fileNameEl ||
        !fileClearBtn ||
        !fileErrorEl ||
        !(submitBtn instanceof HTMLButtonElement)
    ) {
        return;
    }

    const maxBytes = Number(form.dataset.maxBytes || 5 * 1024 * 1024);
    const allowedExt = new Set(["png", "jpg", "jpeg", "webp"]);
    const allowedMime = new Set(["image/png", "image/jpeg", "image/webp"]);

    const formatSize = (bytes) => (
        bytes >= 1024 * 1024
            ? `${(bytes / (1024 * 1024)).toFixed(1)} MB`
            : `${Math.max(1, Math.round(bytes / 1024))} KB`
    );

    const resetFileState = () => {
        fileMeta.hidden = true;
        fileNameEl.textContent = "";
        fileErrorEl.hidden = true;
        fileErrorEl.textContent = "";
        submitBtn.disabled = false;
    };

    const showFileError = (message) => {
        fileErrorEl.textContent = message;
        fileErrorEl.hidden = false;
        submitBtn.disabled = true;
    };

    const openDialog = () => {
        if (!dialog.open) {
            dialog.showModal();
        }
        if (titleInput instanceof HTMLInputElement) {
            titleInput.focus();
        }
    };

    openButtons.forEach((button) => button.addEventListener("click", openDialog));
    dialog.querySelectorAll("[data-bug-close]").forEach((button) => {
        button.addEventListener("click", () => dialog.close());
    });
    dialog.addEventListener("click", (event) => {
        if (event.target === dialog) {
            dialog.close();
        }
    });

    fileInput.addEventListener("change", () => {
        const file = fileInput.files?.[0];
        resetFileState();
        if (!file) return;

        const ext = file.name.includes(".") ? file.name.split(".").pop().toLowerCase() : "";
        const mimeOk = file.type === "" || allowedMime.has(file.type);

        if (!allowedExt.has(ext) || !mimeOk) {
            showFileError(form.dataset.errorType ?? "Invalid file type.");
            return;
        }
        if (file.size <= 0 || file.size > maxBytes) {
            showFileError(form.dataset.errorSize ?? "File is too large.");
            return;
        }

        fileNameEl.textContent = `${file.name} (${formatSize(file.size)})`;
        fileMeta.hidden = false;
    });

    fileClearBtn.addEventListener("click", () => {
        fileInput.value = "";
        resetFileState();
        fileInput.focus();
    });

    const params = new URLSearchParams(window.location.search);
    if (params.get("bugs") === "1") {
        openDialog();
        params.delete("bugs");
        const query = params.toString();
        window.history.replaceState(null, "", window.location.pathname + (query ? "?" + query : "") + window.location.hash);
    }
})();
