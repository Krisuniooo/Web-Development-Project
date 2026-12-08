(() => {
    const dialog = document.getElementById("weekly-report-dialog");
    const openButton = document.querySelector("[data-report-open]");
    if (!(dialog instanceof HTMLDialogElement) || !openButton) {
        return;
    }

    const emailInput = dialog.querySelector("#report-email");

    const openDialog = () => {
        if (!dialog.open) {
            dialog.showModal();
        }
        if (emailInput instanceof HTMLInputElement) {
            emailInput.focus();
        }
    };

    openButton.addEventListener("click", openDialog);

    dialog.querySelectorAll("[data-report-close]").forEach((button) => {
        button.addEventListener("click", () => dialog.close());
    });

    // Clicking the backdrop outside the modal box closes it
    dialog.addEventListener("click", (event) => {
        if (event.target === dialog) {
            dialog.close();
        }
    });

    const params = new URLSearchParams(window.location.search);
    if (params.get("report") === "1") {
        openDialog();
        params.delete("report");
        const query = params.toString();
        const nextUrl = window.location.pathname + (query ? "?" + query : "") + window.location.hash;
        window.history.replaceState(null, "", nextUrl);
    }
})();
