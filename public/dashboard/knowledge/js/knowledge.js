(() => {

    'use strict';


    const content =
        document.getElementById('knowledgePageContent');


    let selectedBotId = null;
    let loadedDocuments = [];


    function escapeHtml(value) {

        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');

    }


    function setPageLoading(message) {

        content.innerHTML = `
            <section class="card">
                <p>${escapeHtml(message)}</p>
            </section>
        `;

    }


    function renderLayout(bots) {

        content.innerHTML = `

            <section class="knowledge-toolbar">

                <div class="knowledge-toolbar-left">

                    <label
                        class="knowledge-toolbar-label"
                        for="botSelect"
                    >
                        AI Agent
                    </label>

                    <select id="botSelect">

                        <option value="">
                            Select an AI Agent
                        </option>

                    </select>

                </div>

            </section>


            <section class="knowledge-upload-card">

                <div class="knowledge-card-header">

                    <h2>
                        Upload Knowledge
                    </h2>

                    <p>
                        Upload PDF, TXT or Markdown files for this AI agent.
                        Maximum file size: 10 MB.
                    </p>

                </div>


                <form id="uploadForm">

                    <div
                        class="knowledge-upload-area"
                        id="knowledgeDropZone"
                    >

                        <div class="knowledge-upload-icon" aria-hidden="true">
                            ?
                        </div>

                        <div class="knowledge-upload-copy">

                            <strong>
                                Drag & drop your document here
                            </strong>

                            <span>
                                or
                            </span>

                            <label
                                for="documentFile"
                                class="knowledge-browse-button"
                            >
                                Browse Files
                            </label>

                            <small id="selectedFileName">
                                PDF, TXT or MD · Maximum 10 MB
                            </small>

                        </div>

                        <input
                            type="file"
                            id="documentFile"
                            name="document"
                            accept=".pdf,.txt,.md"
                            required
                        >

                    </div>


                    <div class="knowledge-upload-actions">

                        <button
                            type="submit"
                            id="uploadButton"
                        >
                            Upload & Index
                        </button>

                    </div>


                    <div
                        id="uploadStatus"
                        hidden
                    ></div>

                </form>

            </section>


            <section class="knowledge-documents-card">

                <div class="knowledge-documents-header">

                    <div>

                        <h2>
                            Documents
                        </h2>

                        <p>
                            Knowledge currently available to the selected AI agent.
                        </p>

                    </div>


                    <div class="knowledge-documents-actions">

                        <div class="knowledge-search">

                            <span
                                class="knowledge-search-icon"
                                aria-hidden="true"
                            >
                                ?
                            </span>

                            <input
                                type="search"
                                id="documentSearch"
                                placeholder="Search documents..."
                                autocomplete="off"
                            >

                        </div>


                        <button
                            type="button"
                            id="refreshDocumentsButton"
                        >
                            Refresh
                        </button>

                    </div>

                </div>


                <div
                    id="documentsEmpty"
                    hidden
                >
                    Select an AI agent to view its documents.
                </div>


                <div class="knowledge-table-wrapper">

                    <table
                        id="documentsTable"
                        hidden
                    >

                        <thead>

                            <tr>
                                <th>Document</th>
                                <th>Type</th>
                                <th>Status</th>
                                <th>Created</th>
                                <th>Action</th>
                            </tr>

                        </thead>

                        <tbody id="documentsTableBody"></tbody>

                    </table>

                </div>

            </section>

        `;


        const botSelect =
            document.getElementById('botSelect');


        for (const bot of bots) {

            if (bot.status !== 'active') {
                continue;
            }

            const option =
                document.createElement('option');

            option.value =
                String(bot.id);

            option.textContent =
                `${bot.name} (#${bot.id})`;

            botSelect.appendChild(option);

        }


        botSelect.addEventListener(
            'change',
            async () => {

                selectedBotId =
                    Number(botSelect.value) || null;

                await loadDocuments();

            }
        );


        const documentSearch =
            document.getElementById('documentSearch');

        if (documentSearch) {
            documentSearch.addEventListener(
                'input',
                filterDocuments
            );
        }


        const uploadForm =
            document.getElementById('uploadForm');

        const fileInput =
            document.getElementById('documentFile');

        const dropZone =
            document.getElementById('knowledgeDropZone');

        const selectedFileName =
            document.getElementById('selectedFileName');


        function updateSelectedFile(file) {

            if (!file) {

                selectedFileName.textContent =
                    'PDF, TXT or MD · Maximum 10 MB';

                return;

            }

            selectedFileName.textContent =
                `${file.name} · ${formatFileSize(file.size)}`;

        }


        function handleFileSelection(file) {

            if (!file) {
                return;
            }

            const extension =
                file.name.toLowerCase().includes('.')
                    ? file.name.toLowerCase().split('.').pop()
                    : '';

            if (!['pdf', 'txt', 'md'].includes(extension)) {

                setUploadStatus(
                    'Only PDF, TXT and MD files are supported.',
                    'error'
                );

                fileInput.value = '';
                updateSelectedFile(null);

                return;

            }

            if (file.size > 10 * 1024 * 1024) {

                setUploadStatus(
                    'File size cannot exceed 10 MB.',
                    'error'
                );

                fileInput.value = '';
                updateSelectedFile(null);

                return;

            }

            updateSelectedFile(file);

            setUploadStatus('', '');

        }


        fileInput.addEventListener(
            'change',
            () => {

                handleFileSelection(
                    fileInput.files[0]
                );

            }
        );


        dropZone.addEventListener(
            'dragover',
            event => {

                event.preventDefault();

                dropZone.classList.add(
                    'drag-over'
                );

            }
        );


        dropZone.addEventListener(
            'dragleave',
            event => {

                if (
                    event.relatedTarget &&
                    dropZone.contains(event.relatedTarget)
                ) {
                    return;
                }

                dropZone.classList.remove(
                    'drag-over'
                );

            }
        );


        dropZone.addEventListener(
            'drop',
            event => {

                event.preventDefault();

                dropZone.classList.remove(
                    'drag-over'
                );

                const file =
                    event.dataTransfer.files[0];

                if (!file) {
                    return;
                }

                const dataTransfer =
                    new DataTransfer();

                dataTransfer.items.add(file);

                fileInput.files =
                    dataTransfer.files;

                handleFileSelection(file);

            }
        );


        dropZone.addEventListener(
            'click',
            event => {

                if (
                    event.target.closest(
                        '.knowledge-browse-button'
                    )
                ) {
                    return;
                }

                fileInput.click();

            }
        );


        document
            .getElementById('uploadForm')
            .addEventListener(
                'submit',
                uploadDocument
            );


        document
            .getElementById('refreshDocumentsButton')
            .addEventListener(
                'click',
                loadDocuments
            );


        document
            .getElementById('documentsTableBody')
            .addEventListener(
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
                        Number(
                            button.dataset.documentId
                        )
                    );

                }
            );

    }


    function formatFileSize(bytes) {

        const size =
            Number(bytes) || 0;

        if (size < 1024) {
            return `${size} B`;
        }

        if (size < 1024 * 1024) {
            return `${(size / 1024).toFixed(1)} KB`;
        }

        return `${(size / (1024 * 1024)).toFixed(1)} MB`;

    }

    async function loadAgents() {

        const response =
            await fetch(
                '/api/agents/',
                {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: {
                        'Accept':
                            'application/json'
                    }
                }
            );


        const data =
            await response.json();


        if (
            !response.ok ||
            !data.success
        ) {

            throw new Error(
                data.error ||
                'Unable to load AI agents.'
            );

        }


        const bots =
            Array.isArray(data.bots)
                ? data.bots
                : [];


        renderLayout(bots);


        const activeBots =
            bots.filter(
                bot =>
                    bot.status === 'active'
            );


        if (activeBots.length === 1) {

            selectedBotId =
                Number(activeBots[0].id);

            const botSelect =
                document.getElementById('botSelect');

            botSelect.value =
                String(selectedBotId);

            await loadDocuments();

        }

    }


    function renderDocuments(documents) {

        const documentsTable =
            document.getElementById(
                'documentsTable'
            );

        const documentsTableBody =
            document.getElementById(
                'documentsTableBody'
            );

        const documentsEmpty =
            document.getElementById(
                'documentsEmpty'
            );


        documentsTableBody.innerHTML = '';

        documentsTable.hidden = true;
        documentsEmpty.hidden = false;


        if (documents.length === 0) {

            documentsEmpty.hidden = false;

            documentsEmpty.textContent =
                'No matching documents found.';

            return;

        }


        documentsEmpty.hidden = true;
        documentsTable.hidden = false;


        for (const doc of documents) {

            const row =
                document.createElement('tr');


            const status =
                String(
                    doc.status || ''
                ).toLowerCase();


            const statusClass =
                status === 'indexed'
                    ? 'indexed'
                    : status === 'processing'
                        ? 'processing'
                        : status === 'failed'
                            ? 'failed'
                            : '';


            row.innerHTML = `

                <td>
                    <div class="document-name">
                        ${escapeHtml(doc.name)}
                    </div>
                </td>

                <td>
                    ${escapeHtml(doc.file_type)}
                </td>

                <td>
                    <span class="document-status ${statusClass}">
                        ${escapeHtml(doc.status)}
                    </span>
                </td>

                <td>
                    ${escapeHtml(doc.created_at)}
                </td>

                <td>
                    <button
                        type="button"
                        class="document-delete"
                        data-document-id="${Number(doc.id)}"
                    >
                        Delete
                    </button>
                </td>

            `;

            documentsTableBody.appendChild(row);

        }

    }

    async function loadDocuments() {

        const documentsTable =
            document.getElementById(
                'documentsTable'
            );

        const documentsTableBody =
            document.getElementById(
                'documentsTableBody'
            );

        const documentsEmpty =
            document.getElementById(
                'documentsEmpty'
            );


        documentsTableBody.innerHTML = '';

        documentsTable.hidden = true;
        documentsEmpty.hidden = false;


        if (!selectedBotId) {

            documentsEmpty.textContent =
                'Select an AI agent to view its documents.';

            return;

        }


        documentsEmpty.textContent =
            'Loading documents...';


        const response =
            await fetch(
                `/api/knowledge/?bot_id=${encodeURIComponent(selectedBotId)}`,
                {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: {
                        'Accept':
                            'application/json'
                    }
                }
            );


        const data =
            await response.json();


        if (
            !response.ok ||
            !data.success
        ) {

            throw new Error(
                data.error ||
                'Unable to load documents.'
            );

        }


        loadedDocuments = Array.isArray(data.documents) ? data.documents : [];
        renderDocuments(loadedDocuments);

    }

    function filterDocuments() {

        const searchInput =
            document.getElementById(
                'documentSearch'
            );

        const query =
            String(
                searchInput?.value || ''
            )
            .trim()
            .toLowerCase();


        if (!query) {

            renderDocuments(loadedDocuments);

            return;

        }


        const filteredDocuments =
            loadedDocuments.filter((doc) => {

                const name =
                    String(
                        doc.name || ''
                    )
                    .toLowerCase();

                return name.includes(query);

            });


        renderDocuments(filteredDocuments);

    }

    const documentSearch =
        document.getElementById(
            'documentSearch'
        );

    if (documentSearch) {

        documentSearch.addEventListener(
            'input',
            filterDocuments
        );

    }

    async function uploadDocument(event) {

        event.preventDefault();


        const fileInput =
            document.getElementById(
                'documentFile'
            );

        const uploadButton =
            document.getElementById(
                'uploadButton'
            );

        const uploadStatus =
            document.getElementById(
                'uploadStatus'
            );


        if (!selectedBotId) {

            setUploadStatus(
                'Please select an AI agent first.',
                'error'
            );

            return;

        }


        const file =
            fileInput.files[0];


        if (!file) {

            setUploadStatus(
                'Please select a document.',
                'error'
            );

            return;

        }


        const allowedExtensions =
            ['pdf', 'txt', 'md'];


        const fileName =
            file.name.toLowerCase();


        const extension =
            fileName.includes('.')
                ? fileName.split('.').pop()
                : '';


        if (
            !allowedExtensions.includes(
                extension
            )
        ) {

            setUploadStatus(
                'Only PDF, TXT and MD files are supported.',
                'error'
            );

            return;

        }


        if (file.size > 10 * 1024 * 1024) {

            setUploadStatus(
                'File size cannot exceed 10 MB.',
                'error'
            );

            return;

        }


        const formData =
            new FormData();


        formData.append(
            'bot_id',
            String(selectedBotId)
        );


        formData.append(
            'document',
            file
        );


        uploadButton.disabled = true;


        setUploadStatus(
            'Uploading and indexing document...',
            'loading'
        );


        try {

            const response =
                await fetch(
                    '/api/knowledge/upload.php',
                    {
                        method: 'POST',
                        credentials: 'same-origin',
                        body: formData
                    }
                );


            const data =
                await response.json();


            if (
                !response.ok ||
                !data.success
            ) {

                throw new Error(
                    data.error ||
                    'Document upload failed.'
                );

            }


            setUploadStatus(
                `Document indexed successfully. ${Number(data.chunks || 0)} chunks created.`,
                'success'
            );


            document
                .getElementById('uploadForm')
                .reset();


            await loadDocuments();

        } catch (error) {

            setUploadStatus(
                error.message ||
                'Document upload failed.',
                'error'
            );

        } finally {

            uploadButton.disabled = false;

        }

    }


    function setUploadStatus(
        message,
        type = ''
    ) {

        const uploadStatus =
            document.getElementById(
                'uploadStatus'
            );


        uploadStatus.hidden =
            !message;


        uploadStatus.textContent =
            message;


        uploadStatus.className =
            type;

    }


    let pendingDeleteDocumentId = null;


    function openDeleteDocumentModal(documentId) {

        const modal =
            document.getElementById(
                'deleteDocumentModal'
            );

        const documentName =
            document.getElementById(
                'deleteDocumentName'
            );

        const error =
            document.getElementById(
                'deleteDocumentError'
            );

        const confirmButton =
            document.getElementById(
                'confirmDeleteDocumentBtn'
            );


        const documentsTableBody =
            document.getElementById(
                'documentsTableBody'
            );


        const button =
            documentsTableBody.querySelector(
                `[data-document-id="${Number(documentId)}"]`
            );


        const row =
            button
                ? button.closest('tr')
                : null;


        const nameElement =
            row
                ? row.querySelector('.document-name')
                : null;


        pendingDeleteDocumentId =
            Number(documentId);


        documentName.textContent =
            nameElement
                ? nameElement.textContent.trim()
                : 'Document';


        error.hidden = true;
        error.textContent = '';

        confirmButton.disabled = false;
        confirmButton.textContent = 'Delete Document';

        modal.hidden = false;

    }


    function closeDeleteDocumentModal() {

        const modal =
            document.getElementById(
                'deleteDocumentModal'
            );

        const error =
            document.getElementById(
                'deleteDocumentError'
            );


        pendingDeleteDocumentId = null;

        error.hidden = true;
        error.textContent = '';

        modal.hidden = true;

    }


    async function deleteDocument(
        documentId
    ) {

        if (!documentId) {
            return;
        }


        openDeleteDocumentModal(
            documentId
        );

    }


    async function confirmDeleteDocument() {

        if (!pendingDeleteDocumentId) {
            return;
        }


        const documentId =
            pendingDeleteDocumentId;


        const confirmButton =
            document.getElementById(
                'confirmDeleteDocumentBtn'
            );

        const error =
            document.getElementById(
                'deleteDocumentError'
            );


        confirmButton.disabled = true;

        confirmButton.textContent =
            'Deleting...';


        error.hidden = true;
        error.textContent = '';


        try {

            const response =
                await fetch(
                    '/api/knowledge/delete.php',
                    {
                        method: 'POST',

                        credentials: 'same-origin',

                        headers: {
                            'Content-Type':
                                'application/json',

                            'Accept':
                                'application/json'
                        },

                        body: JSON.stringify({
                            document_id:
                                documentId
                        })
                    }
                );


            const data =
                await response.json();


            if (
                !response.ok ||
                !data.success
            ) {

                throw new Error(
                    data.error ||
                    'Unable to delete document.'
                );

            }


            closeDeleteDocumentModal();

            await loadDocuments();

        } catch (errorValue) {

            error.textContent =
                errorValue.message ||
                'Unable to delete document.';

            error.hidden = false;

            confirmButton.disabled = false;

            confirmButton.textContent =
                'Delete Document';

        }

    }


    function initDeleteDocumentModal() {

        const closeButton =
            document.getElementById(
                'closeDeleteDocumentModalBtn'
            );

        const cancelButton =
            document.getElementById(
                'cancelDeleteDocumentBtn'
            );

        const confirmButton =
            document.getElementById(
                'confirmDeleteDocumentBtn'
            );

        const backdrop =
            document.querySelector(
                '[data-delete-document-modal-close]'
            );


        closeButton.addEventListener(
            'click',
            closeDeleteDocumentModal
        );


        cancelButton.addEventListener(
            'click',
            closeDeleteDocumentModal
        );


        backdrop.addEventListener(
            'click',
            closeDeleteDocumentModal
        );


        confirmButton.addEventListener(
            'click',
            confirmDeleteDocument
        );

    }

    async function init() {

        setPageLoading(
            'Loading Knowledge Base...'
        );

        initDeleteDocumentModal();


        try {

            await loadAgents();

        } catch (error) {

            content.innerHTML = `

                <section class="card">

                    <h2>
                        Unable to load Knowledge Base
                    </h2>

                    <p>
                        ${escapeHtml(
                            error.message ||
                            'An unexpected error occurred.'
                        )}
                    </p>

                </section>

            `;

        }

    }


    init();

})();















