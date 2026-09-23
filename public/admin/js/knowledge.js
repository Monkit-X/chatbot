(() => {

    'use strict';

    const botSelect =
        document.getElementById('botSelect');

    const uploadForm =
        document.getElementById('uploadForm');

    const documentFile =
        document.getElementById('documentFile');

    const uploadButton =
        document.getElementById('uploadButton');

    const uploadStatus =
        document.getElementById('uploadStatus');

    const documentsTable =
        document.getElementById('documentsTable');

    const documentsTableBody =
        document.getElementById('documentsTableBody');

    const documentsEmpty =
        document.getElementById('documentsEmpty');

    const refreshDocumentsButton =
        document.getElementById('refreshDocumentsButton');


    function escapeHtml(value) {

        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');

    }


    function setStatus(message, type = '') {

        uploadStatus.hidden = !message;

        uploadStatus.textContent = message;

        uploadStatus.className =
            'form-status' +
            (type ? ` ${type}` : '');

    }


    async function checkSession() {

        const response =
            await fetch('/api/admin-session.php', {
                credentials: 'same-origin'
            });

        if (!response.ok) {
            window.location.href = '/admin/login.html';
            return false;
        }

        const data = await response.json();

        if (!data.authenticated) {
            window.location.href = '/admin/login.html';
            return false;
        }

        return true;

    }


    async function loadBots() {

        const response =
            await fetch('/api/admin-bots.php', {
                credentials: 'same-origin'
            });

        const data =
            await response.json();

        if (!response.ok || !data.success) {
            throw new Error(
                data.error || 'Unable to load bots.'
            );
        }

        botSelect.innerHTML =
            '<option value="">Select a bot</option>';

        for (const bot of data.bots) {

            if (bot.status !== 'active') {
                continue;
            }

            const option =
                document.createElement('option');

            option.value = bot.id;
            option.textContent =
                `${bot.name} (#${bot.id})`;

            botSelect.appendChild(option);

        }

    }


    async function loadDocuments() {

        const botId =
            Number(botSelect.value);

        documentsTableBody.innerHTML = '';

        documentsEmpty.hidden = true;
        documentsTable.hidden = false;

        if (!botId) {
            documentsEmpty.hidden = false;
            documentsEmpty.textContent =
                'Select a bot to view its documents.';
            return;
        }

        const response =
            await fetch(
                `/api/admin-list-documents.php?bot_id=${encodeURIComponent(botId)}`,
                {
                    credentials: 'same-origin'
                }
            );

        const data =
            await response.json();

        if (!response.ok || !data.success) {
            throw new Error(
                data.error ||
                'Unable to load documents.'
            );
        }

        const documents =
            Array.isArray(data.documents)
                ? data.documents
                : [];

        if (documents.length === 0) {
            documentsEmpty.hidden = false;
            documentsEmpty.textContent =
                'No documents uploaded for this bot yet.';
            documentsTable.hidden = true;
            return;
        }

        documentsTable.hidden = false;

        for (const doc of documents) {

            const row =
                document.createElement('tr');

            row.innerHTML = `
                <td>
                    ${escapeHtml(doc.name)}
                </td>

                <td>
                    ${escapeHtml(doc.file_type)}
                </td>

                <td>
                    ${escapeHtml(doc.status)}
                </td>

                <td>
                    ${escapeHtml(doc.created_at)}
                </td>

                <td>
                    <button
                        type="button"
                        class="table-action delete-action"
                        data-document-id="${Number(doc.id)}"
                    >
                        Delete
                    </button>
                </td>
            `;

            documentsTableBody.appendChild(row);

        }

    }


    async function uploadDocument(event) {

        event.preventDefault();

        const botId =
            Number(botSelect.value);

        if (!botId) {
            setStatus(
                'Please select a bot first.',
                'error'
            );
            return;
        }

        const file =
            documentFile.files[0];

        if (!file) {
            setStatus(
                'Please select a document.',
                'error'
            );
            return;
        }

        const formData =
            new FormData();

        formData.append(
            'bot_id',
            String(botId)
        );

        formData.append(
            'document',
            file
        );

        uploadButton.disabled = true;

        setStatus(
            'Uploading and indexing document...',
            'loading'
        );

        try {

            const response =
                await fetch(
                    '/api/admin-upload-document.php',
                    {
                        method: 'POST',
                        body: formData,
                        credentials: 'same-origin'
                    }
                );

            const data =
                await response.json();

            if (!response.ok || !data.success) {
                throw new Error(
                    data.error ||
                    'Document upload failed.'
                );
            }

            setStatus(
                `Document indexed successfully. ${data.chunks} chunks created.`,
                'success'
            );

            uploadForm.reset();

            await loadDocuments();

        } catch (error) {

            setStatus(
                error.message ||
                'Document upload failed.',
                'error'
            );

        } finally {

            uploadButton.disabled = false;

        }

    }


    async function deleteDocument(documentId) {

        if (
            !window.confirm(
                'Delete this document and its indexed knowledge?'
            )
        ) {
            return;
        }

        try {

            const response =
                await fetch(
                    '/api/admin-delete-document.php',
                    {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type':
                                'application/json'
                        },
                        body: JSON.stringify({
                            document_id:
                                Number(documentId)
                        })
                    }
                );

            const data =
                await response.json();

            if (!response.ok || !data.success) {
                throw new Error(
                    data.error ||
                    'Unable to delete document.'
                );
            }

            await loadDocuments();

        } catch (error) {

            window.alert(
                error.message ||
                'Unable to delete document.'
            );

        }

    }


    documentsTableBody.addEventListener(
        'click',
        event => {

            const button =
                event.target.closest(
                    '[data-document-id]'
                );

            if (!button) {
                return;
            }

            deleteDocument(
                button.dataset.documentId
            );

        }
    );


    botSelect.addEventListener(
        'change',
        async () => {

            try {
                await loadDocuments();
            } catch (error) {
                window.alert(error.message);
            }

        }
    );


    refreshDocumentsButton.addEventListener(
        'click',
        async () => {

            try {
                await loadDocuments();
            } catch (error) {
                window.alert(error.message);
            }

        }
    );


    uploadForm.addEventListener(
        'submit',
        uploadDocument
    );


    async function init() {

        try {

            const authenticated =
                await checkSession();

            if (!authenticated) {
                return;
            }

            await loadBots();
            await loadDocuments();

        } catch (error) {

            window.alert(
                error.message ||
                'Unable to load Knowledge Base.'
            );

        }

    }


    init();

})();
