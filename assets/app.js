document.addEventListener("DOMContentLoaded", () => {
    const root = document.querySelector("[data-notify-app]");

    if (!root) {
        return;
    }

    const config = JSON.parse(root.dataset.notifyApp || "{}");
    const baseUrl = config.baseUrl || "";
    const templates = config.templates || {};
    const form = document.getElementById("dispatch-form");
    const templateSelect = document.getElementById("template-key");
    const notificationTypeField = document.getElementById("notification-type");
    const templateTextarea = document.getElementById("template-body");
    const dispatchButton = document.getElementById("dispatch-button");
    const resetTemplateButton = document.getElementById("reset-template");
    const messageBanner = document.getElementById("status-message");
    const statusBadge = document.getElementById("job-status");
    const jobMeta = document.getElementById("job-meta");
    const progressFill = document.getElementById("progress-fill");
    const totalCount = document.getElementById("total-count");
    const processedCount = document.getElementById("processed-count");
    const sentCount = document.getElementById("sent-count");
    const failedCount = document.getElementById("failed-count");
    const activityList = document.getElementById("activity-list");
    const emptyActivity = document.getElementById("activity-empty");
    const deleteForms = document.querySelectorAll("[data-confirm-delete]");
    const deleteAllForm = document.querySelector("[data-confirm-delete-all]");
    const editButtons = document.querySelectorAll("[data-edit-student]");
    const editCancelButtons = document.querySelectorAll("[data-edit-cancel]");

    let currentJobId = null;
    let pollingHandle = null;

    const setBanner = (message, isError = false) => {
        messageBanner.textContent = message;
        messageBanner.className = isError ? "error-banner" : "callout";
    };

    const statusClass = (status) => {
        switch (status) {
            case "sent":
            case "completed":
                return "status-success";
            case "processing":
            case "sending":
                return "status-info";
            case "queued":
            case "pending":
                return "status-warning";
            case "failed":
            case "completed_with_errors":
            case "cancelled":
                return "status-danger";
            default:
                return "status-neutral";
        }
    };

    const setJobSummary = (job) => {
        if (!job) {
            return;
        }

        statusBadge.textContent = (job.status || "queued").replaceAll("_", " ");
        statusBadge.className = `status-badge ${statusClass(job.status || "queued")}`;
        jobMeta.textContent = `Job #${job.id} • ${job.class_name} • ${job.notification_type}`;
        progressFill.style.width = `${job.progress_percent || 0}%`;
        totalCount.textContent = job.total_students || 0;
        processedCount.textContent = job.processed_count || 0;
        sentCount.textContent = job.sent_count || 0;
        failedCount.textContent = job.failed_count || 0;
    };

    const setActivityItems = (items) => {
        activityList.innerHTML = "";

        if (!Array.isArray(items) || items.length === 0) {
            emptyActivity.hidden = false;
            return;
        }

        emptyActivity.hidden = true;

        items.forEach((item) => {
            const wrapper = document.createElement("article");
            wrapper.className = "activity-item";

            const heading = document.createElement("div");
            const name = document.createElement("strong");
            name.textContent = item.student_name || "Unknown Student";
            heading.appendChild(name);

            const badge = document.createElement("span");
            badge.className = `status-badge ${statusClass(item.status || "pending")}`;
            badge.textContent = item.status || "pending";
            heading.appendChild(badge);

            const details = document.createElement("p");
            const parts = [
                item.phone_number || "No phone number",
                item.http_code ? `HTTP ${item.http_code}` : null,
                item.processed_at ? `Processed ${item.processed_at}` : "Waiting to process",
                item.last_error || null,
            ].filter(Boolean);
            details.textContent = parts.join(" • ");

            wrapper.appendChild(heading);
            wrapper.appendChild(details);
            activityList.appendChild(wrapper);
        });
    };

    const pollStatus = async () => {
        if (!currentJobId) {
            return;
        }

        try {
            const response = await fetch(`${baseUrl}/api/job_status.php?job_id=${currentJobId}`);
            const payload = await response.json();

            if (!response.ok || !payload.success) {
                throw new Error(payload.message || "Unable to load job status.");
            }

            setJobSummary(payload.job);
            setActivityItems(payload.items || []);

            const isComplete = ["completed", "completed_with_errors", "failed", "cancelled"].includes(
                payload.job.status
            );

            if (isComplete) {
                clearInterval(pollingHandle);
                pollingHandle = null;
                dispatchButton.disabled = false;
                setBanner(
                    payload.job.failed_count > 0
                        ? "Dispatch finished with some failures. Review the live log below."
                        : "Dispatch finished successfully. All queued SMS messages were processed."
                );
            }
        } catch (error) {
            clearInterval(pollingHandle);
            pollingHandle = null;
            dispatchButton.disabled = false;
            setBanner(error.message || "Polling stopped because the job status could not be loaded.", true);
        }
    };

    const beginPolling = () => {
        if (pollingHandle) {
            clearInterval(pollingHandle);
        }

        pollStatus();
        pollingHandle = setInterval(pollStatus, 2000);
    };

    const applyTemplate = (force = false) => {
        const templateKey = templateSelect.value;
        const template = templates[templateKey];

        if (!template) {
            return;
        }

        notificationTypeField.value = template.notification_type || "custom";

        if (force || templateTextarea.dataset.dirty !== "true") {
            templateTextarea.value = template.message_body || "";
            templateTextarea.dataset.dirty = "false";
        }
    };

    templateSelect.addEventListener("change", () => applyTemplate(false));

    templateTextarea.addEventListener("input", () => {
        templateTextarea.dataset.dirty = "true";
    });

    resetTemplateButton.addEventListener("click", () => applyTemplate(true));

    deleteForms.forEach((deleteForm) => {
        deleteForm.addEventListener("submit", (event) => {
            if (!confirm("Delete this student record?")) {
                event.preventDefault();
            }
        });
    });

    if (deleteAllForm) {
        deleteAllForm.addEventListener("submit", (event) => {
            const confirmed = confirm(
                "Delete all student records? This will also remove student-linked dispatch items and SMS logs."
            );

            if (!confirmed) {
                event.preventDefault();
            }
        });
    }

    editButtons.forEach((editButton) => {
        editButton.addEventListener("click", () => {
            const row = document.getElementById(`edit-student-${editButton.dataset.editStudent}`);

            if (row) {
                row.hidden = !row.hidden;
            }
        });
    });

    editCancelButtons.forEach((cancelButton) => {
        cancelButton.addEventListener("click", () => {
            const row = document.getElementById(`edit-student-${cancelButton.dataset.editCancel}`);

            if (row) {
                row.hidden = true;
            }
        });
    });

    form.addEventListener("submit", async (event) => {
        event.preventDefault();

        if (dispatchButton.disabled) {
            return;
        }

        dispatchButton.disabled = true;
        setBanner("Preparing the dispatch queue and rendering student messages...");

        const formData = new FormData(form);

        try {
            const response = await fetch(`${baseUrl}/api/start_dispatch.php`, {
                method: "POST",
                body: formData,
            });
            const payload = await response.json();

            if (!response.ok || !payload.success) {
                throw new Error(payload.message || "Unable to create the dispatch queue.");
            }

            currentJobId = payload.job.id;
            setJobSummary(payload.job);
            setActivityItems(payload.items || []);
            setBanner("Dispatch queued. The server is now sending SMS requests one by one with throttling.");
            beginPolling();

            fetch(`${baseUrl}/api/process_job.php?job_id=${currentJobId}`, {
                method: "POST",
                headers: {
                    "X-Requested-With": "XMLHttpRequest",
                },
            }).catch(() => {
                setBanner("The background processor stopped unexpectedly. You can reload and retry the job.", true);
                dispatchButton.disabled = false;
            });
        } catch (error) {
            dispatchButton.disabled = false;
            setBanner(error.message || "Unable to start the dispatch process.", true);
        }
    });

    applyTemplate(true);
});
