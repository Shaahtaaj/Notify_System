document.addEventListener("DOMContentLoaded", () => {
    const root = document.querySelector("[data-notify-app]");

    if (!root) {
        return;
    }

    const config = JSON.parse(root.dataset.notifyApp || "{}");
    const baseUrl = config.baseUrl || "";
    const templates = config.templates || {};
    const students = Array.isArray(config.students) ? config.students : [];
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
    const studentToggleButtons = document.querySelectorAll("[data-student-toggle]");
    const previewStudentName = document.getElementById("preview-student-name");
    const messagePreview = document.getElementById("message-preview");
    const smsCounter = document.getElementById("sms-counter");
    const smsCounterHelp = document.getElementById("sms-counter-help");
    const studentSearch = document.getElementById("student-search");
    const studentRows = document.querySelectorAll("[data-student-row]");
    const studentFilterCount = document.getElementById("student-filter-count");
    const studentSearchEmpty = document.getElementById("student-search-empty");
    const placeholderButtons = document.querySelectorAll("[data-placeholder]");

    let currentJobId = null;
    let pollingHandle = null;
    let currentSmsEstimate = { length: 0, messages: 0, unicode: false };

    const setBanner = (message, isError = false) => {
        messageBanner.textContent = message;
        messageBanner.className = isError ? "error-banner" : "callout";
    };

    const renderTemplate = (template, student) =>
        template.replace(/\{([a-zA-Z0-9_]+)\}/g, (_, key) => {
            const value = student && Object.prototype.hasOwnProperty.call(student, key) ? student[key] : "";

            return String(value ?? "").trim();
        });

    const isUnicodeText = (text) => Array.from(text).some((character) => character.charCodeAt(0) > 127);

    const smsEstimate = (text) => {
        const length = Array.from(text).length;
        const unicode = isUnicodeText(text);
        const singleLimit = unicode ? 70 : 160;
        const multipartLimit = unicode ? 67 : 153;
        const messages = length === 0 ? 0 : length <= singleLimit ? 1 : Math.ceil(length / multipartLimit);

        return { length, messages, unicode };
    };

    const updateMessagePreview = () => {
        const student = students[0] || null;
        const rendered = student ? renderTemplate(templateTextarea.value || "", student) : "";
        const estimate = smsEstimate(rendered);
        currentSmsEstimate = estimate;

        if (previewStudentName) {
            previewStudentName.textContent = student
                ? `${student.student_name || "Student"} • ${student.attendance_summary || ""}`
                : "No student selected";
        }

        if (messagePreview) {
            messagePreview.textContent = student
                ? rendered || "Type a message template to preview the final SMS text."
                : "Load students to preview the final SMS text.";
        }

        if (smsCounter) {
            smsCounter.textContent = `${estimate.length} chars • ${estimate.messages} SMS`;
        }

        if (smsCounterHelp) {
            smsCounterHelp.textContent = estimate.unicode
                ? "Unicode/Sindhi text usually fits 70 characters per SMS, then 67 per part."
                : "English text usually fits 160 characters per SMS, then 153 per part.";
        }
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

        updateMessagePreview();
    };

    templateSelect.addEventListener("change", () => applyTemplate(false));

    templateTextarea.addEventListener("input", () => {
        templateTextarea.dataset.dirty = "true";
        updateMessagePreview();
    });

    resetTemplateButton.addEventListener("click", () => applyTemplate(true));

    placeholderButtons.forEach((button) => {
        button.addEventListener("click", () => {
            const token = `{${button.dataset.placeholder}}`;
            const start = templateTextarea.selectionStart ?? templateTextarea.value.length;
            const end = templateTextarea.selectionEnd ?? templateTextarea.value.length;

            templateTextarea.value = `${templateTextarea.value.slice(0, start)}${token}${templateTextarea.value.slice(end)}`;
            templateTextarea.focus();
            templateTextarea.setSelectionRange(start + token.length, start + token.length);
            templateTextarea.dataset.dirty = "true";
            updateMessagePreview();
        });
    });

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

    studentToggleButtons.forEach((toggleButton) => {
        toggleButton.addEventListener("click", () => {
            const row = document.querySelector(`[data-student-row][data-student-id="${toggleButton.dataset.studentToggle}"]`);
            const editRow = document.querySelector(`[data-edit-row="${toggleButton.dataset.studentToggle}"]`);

            if (!row) {
                return;
            }

            const isExpanded = row.classList.toggle("is-expanded");
            toggleButton.setAttribute("aria-label", isExpanded ? "Hide student details" : "Show student details");

            if (!isExpanded && editRow) {
                editRow.hidden = true;
            }
        });
    });

    if (studentSearch) {
        studentSearch.addEventListener("input", () => {
            const query = studentSearch.value.trim().toLowerCase();
            let visibleCount = 0;

            studentRows.forEach((row) => {
                const isVisible = query === "" || (row.dataset.searchText || "").includes(query);
                const editRow = document.querySelector(`[data-edit-row="${row.dataset.studentId}"]`);

                row.hidden = !isVisible;

                if (!isVisible && editRow) {
                    editRow.hidden = true;
                }

                if (isVisible) {
                    visibleCount++;
                }
            });

            if (studentFilterCount) {
                studentFilterCount.textContent = visibleCount;
            }

            if (studentSearchEmpty) {
                studentSearchEmpty.hidden = visibleCount !== 0;
            }
        });
    }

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

        const confirmed = confirm(
            `Dispatch ${students.length} SMS messages?\nEstimated size per message: ${currentSmsEstimate.length} chars, ${currentSmsEstimate.messages} SMS part(s).`
        );

        if (!confirmed) {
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
    updateMessagePreview();
});
