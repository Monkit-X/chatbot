(() => {

    'use strict';


    const content =
        document.getElementById('knowledgePageContent');


    let selectedBotId = null;
    let loadedDocuments = [];
    let currentStorageQuota = null;

    function renderStorageQuota(quota) {
        currentStorageQuota = quota || null;
        const box = document.getElementById('storageQuotaBox');
        if (!box) return;

        if (!quota) {
            box.innerHTML = '';
            return;
        }

        const isUnlimited = quota.is_unlimited || quota.limit_mb === -1;
        const usedMb = parseFloat(quota.used_mb || 0);
        const limitMb = isUnlimited ? 'Unlimited' : quota.limit_mb + ' MB';
        const pct = isUnlimited ? 0 : Math.min(100, Math.round((usedMb / Math.max(1, quota.limit_mb)) * 100));
        const isExceeded = !quota.allowed;
        const barColor = isExceeded ? '#ef4444' : (pct > 80 ? '#f59e0b' : '#6366f1');

        box.innerHTML = `
            <div style="background:#ffffff; border:1px solid #e2e8f0; border-radius:10px; padding:16px 20px; box-shadow:0 1px 3px rgba(0,0,0,0.05); margin-bottom:16px;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                    <div style="display:flex; align-items:center; gap:8px;">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#6366f1" stroke-width="2"><path d="M4 22h14a2 2 0 0 0 2-2V7.5L14.5 2H6a2 2 0 0 0-2 2v4"/><polyline points="14 2 14 8 20 8"/><path d="M2 15h10"/><path d="m9 18 3-3-3-3"/></svg>
                        <span style="font-size:13px; font-weight:600; color:#334155;">Knowledge Base Storage Quota</span>
                    </div>
                    <div style="font-size:13px; font-weight:700; color:${isExceeded ? '#dc2626' : '#0f172a'};">
                        ${usedMb} MB / ${limitMb} ${isUnlimited ? '' : `(${pct}%)`}
                    </div>
                </div>
                ${isUnlimited ? '' : `
                    <div style="height:6px; background:#f1f5f9; border-radius:999px; overflow:hidden; margin-bottom:8px;">
                        <div style="width:${pct}%; height:100%; background:${barColor}; border-radius:999px; transition:width 0.3s ease;"></div>
                    </div>
                `}
                ${isExceeded ? `
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-top:8px; padding-top:8px; border-top:1px solid #fee2e2;">
                        <span style="font-size:12px; color:#dc2626; font-weight:500;">
                            Storage limit reached. Upgrade your subscription to add more files or crawl web pages.
                        </span>
                        <a href="/dashboard/billing/" class="primary-btn" style="text-decoration:none; padding:4px 10px; font-size:12px; border-radius:6px;">Upgrade Plan</a>
                    </div>
                ` : ''}
            </div>
        `;
    }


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


            <div id="storageQuotaBox"></div>
            <section class="knowledge-upload-card">

                <div class="knowledge-card-header">

                    <h2>
                        Add Knowledge
                    </h2>

                    <p>
                        Upload documents or crawl public website URLs to train this AI agent.
                    </p>

                </div>

                <div class="knowledge-tabs" style="display: flex; gap: 8px; margin-bottom: 20px;">
                    <button type="button" class="knowledge-tab-btn active" id="tabFileUpload" style="padding: 9px 18px; border-radius: 8px; font-weight: 600; cursor: pointer; border: 1px solid #cbd5e1; background: #ffffff; color: #0f172a;">
                        File Upload (PDF, TXT, MD)
                    </button>
                    <button type="button" class="knowledge-tab-btn" id="tabUrlCrawl" style="padding: 9px 18px; border-radius: 8px; font-weight: 600; cursor: pointer; border: 1px solid #e2e8f0; background: #f8fafc; color: #64748b;">
                        Crawl Website URL
                    </button>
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
                                PDF, TXT or MD ï¿½ Maximum 10 MB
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

                <form id="crawlUrlForm" style="display: none;">
                    <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 22px; margin-bottom: 16px;">
                        <label for="crawlUrlInput" style="display: block; font-weight: 600; font-size: 14px; margin-bottom: 8px; color: #0f172a;">
                            Public Webpage URL
                        </label>
                        <div style="display: flex; gap: 12px; align-items: center;">
                            <input
                                type="url"
                                id="crawlUrlInput"
                                placeholder="https://example.com/about or https://docs.example.com"
                                style="flex: 1; padding: 12px 16px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; outline: none; background: #fff;"
                            >
                            <button
                                type="submit"
                                id="crawlButton"
                                style="padding: 12px 24px; background: #2563eb; color: #fff; font-weight: 600; border-radius: 6px; border: none; cursor: pointer; white-space: nowrap;"
                            >
                                Crawl &amp; Index
                            </button>
                        </div>
                        <small style="display: block; color: #64748b; margin-top: 8px; font-size: 12px;">
                            Extracts readable text, strips HTML boilerplate, and vectors chunks into Qdrant for RAG.
                        </small>
                    </div>

                    <div id="crawlStatus" hidden></div>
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
            const option = document.createElement('option');
            option.value = String(bot.id);
            option.textContent = bot.status === 'active'
                ? `${bot.name} (#${bot.id})`
                : `${bot.name} (#${bot.id}) [${bot.status}]`;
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
                    'PDF, TXT or MD ï¿½ Maximum 10 MB';

                return;

            }

            selectedFileName.textContent =
                `${file.name} ï¿½ ${formatFileSize(file.size)}`;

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

        const tabFile = document.getElementById('tabFileUpload');
        const tabUrl = document.getElementById('tabUrlCrawl');
        const uploadFormEl = document.getElementById('uploadForm');
        const crawlUrlFormEl = document.getElementById('crawlUrlForm');

        if (tabFile && tabUrl && uploadFormEl && crawlUrlFormEl) {
            tabFile.addEventListener('click', () => {
                tabFile.classList.add('active');
                tabFile.style.background = '#ffffff';
                tabFile.style.color = '#0f172a';
                tabFile.style.borderColor = '#cbd5e1';

                tabUrl.classList.remove('active');
                tabUrl.style.background = '#f8fafc';
                tabUrl.style.color = '#64748b';
                tabUrl.style.borderColor = '#e2e8f0';

                uploadFormEl.style.display = 'block';
                crawlUrlFormEl.style.display = 'none';
            });

            tabUrl.addEventListener('click', () => {
                tabUrl.classList.add('active');
                tabUrl.style.background = '#ffffff';
                tabUrl.style.color = '#0f172a';
                tabUrl.style.borderColor = '#cbd5e1';

                tabFile.classList.remove('active');
                tabFile.style.background = '#f8fafc';
                tabFile.style.color = '#64748b';
                tabFile.style.borderColor = '#e2e8f0';

                uploadFormEl.style.display = 'none';
                crawlUrlFormEl.style.display = 'block';
            });

            crawlUrlFormEl.addEventListener('submit', crawlWebpage);
        }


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


        const defaultBot = bots.find(bot => bot.status === 'active') || bots[0];

        if (defaultBot) {
            selectedBotId = Number(defaultBot.id);
            const botSelect = document.getElementById('botSelect');
            if (botSelect) {
                botSelect.value = String(selectedBotId);
            }
            await loadDocuments();
        } else {
            const documentsEmpty = document.getElementById('documentsEmpty');
            if (documentsEmpty) {
                documentsEmpty.hidden = false;
                documentsEmpty.innerHTML = `
                    <div style="padding: 24px; text-align: center;">
                        <p style="margin-bottom: 12px; color: #64748b;">No AI agents found for this organization.</p>
                        <a href="/dashboard/agents/" class="primary-btn" style="display: inline-block; padding: 8px 16px; text-decoration: none;">Create an AI Agent First</a>
                    </div>
                `;
            }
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
        renderStorageQuota(data.storage_quota);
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

    async function crawlWebpage(event) {
        event.preventDefault();
        const urlInput = document.getElementById('crawlUrlInput');
        const crawlButton = document.getElementById('crawlButton');
        const crawlStatus = document.getElementById('crawlStatus');

        function setCrawlStatus(msg, type = '') {
            crawlStatus.hidden = !msg;
            crawlStatus.textContent = msg;
            crawlStatus.className = type;
        }

        if (!selectedBotId) {
            setCrawlStatus('Please select an AI agent first.', 'error');
            return;
        }

        const url = String(urlInput?.value || '').trim();
        if (!url) {
            setCrawlStatus('Please enter a valid website URL.', 'error');
            return;
        }

        crawlButton.disabled = true;
        setCrawlStatus('Crawling webpage, extracting clean content, and generating embeddings in Qdrant...', 'loading');

        try {
            const response = await fetch('/api/knowledge/crawl.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    bot_id: selectedBotId,
                    url: url
                })
            });

            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to crawl and index website.');
            }

            setCrawlStatus(
                data.already_indexed
                    ? 'Webpage content is already up-to-date in knowledge base.'
                    : `Webpage indexed successfully! ${Number(data.chunks || 0)} chunks vectorized into Qdrant.`,
                'success'
            );

            if (urlInput) {
                urlInput.value = '';
            }

            await loadDocuments();
        } catch (error) {
            setCrawlStatus(error.message || 'Failed to crawl and index website.', 'error');
        } finally {
            crawlButton.disabled = false;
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


        if (documentName) {
            documentName.textContent =
                nameElement
                    ? nameElement.textContent.trim()
                    : 'Document';
        }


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


        if (closeButton) {
            closeButton.addEventListener(
                'click',
                closeDeleteDocumentModal
            );
        }

        if (cancelButton) {
            cancelButton.addEventListener(
                'click',
                closeDeleteDocumentModal
            );
        }

        if (backdrop) {
            backdrop.addEventListener(
                'click',
                closeDeleteDocumentModal
            );
        }

        if (confirmButton) {
            confirmButton.addEventListener(
                'click',
                confirmDeleteDocument
            );
        }

    }

    async function init() {

        setPageLoading(
            'Loading Knowledge Base...'
        );

        try {
            initDeleteDocumentModal();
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

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

})();















