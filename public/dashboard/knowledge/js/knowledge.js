(() => {

    'use strict';


    const content =
        document.getElementById('knowledgePageContent');


    let selectedBotId = null;
    let loadedDocuments = [];
    let currentStorageQuota = null;
    let documentsPollTimer = null;

    function renderStorageQuota(quota) {
        currentStorageQuota = quota || null;
        const box = document.getElementById('storageQuotaBox');
        if (!box) return;

        if (!quota) {
            box.innerHTML = '';
            return;
        }

        const isUnlimited = quota.is_unlimited || quota.limit_mb === -1;
        const usedFormatted = quota.used_formatted || (quota.used_bytes ? formatFileSize(quota.used_bytes) : '0 KB');
        const limitFormatted = isUnlimited ? 'Unlimited' : (quota.limit_formatted || (quota.limit_mb + ' MB'));
        const pct = isUnlimited ? 0 : Math.min(100, Math.round(quota.percent_used !== undefined ? quota.percent_used : (quota.limit_bytes ? (quota.used_bytes / quota.limit_bytes) * 100 : 0)));
        const isExceeded = !quota.allowed || (quota.remaining_bytes !== undefined && quota.remaining_bytes <= 0 && !isUnlimited);
        const barColor = isExceeded ? '#ef4444' : (pct > 80 ? '#f59e0b' : '#6366f1');

        // Dynamic update of upload file size hint in dropzone
        const fileHint = document.getElementById('selectedFileName');
        const fileInput = document.getElementById('documentFile');
        if (fileHint && (!fileInput || !fileInput.files || fileInput.files.length === 0)) {
            const maxSingleFormatted = quota.max_file_size_formatted || (quota.limit_mb ? (quota.limit_mb + ' MB') : '1 MB');
            fileHint.textContent = `PDF, DOCX, DOC, TXT, MD, CSV, XLSX, XLS, HTML, JSON • Maximum ${maxSingleFormatted}`;
        }

        box.innerHTML = `
            <div style="background:#ffffff; border:1px solid ${isExceeded ? '#fecaca' : '#e2e8f0'}; border-radius:10px; padding:16px 20px; box-shadow:0 1px 3px rgba(0,0,0,0.05); margin-bottom:16px;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                    <div style="display:flex; align-items:center; gap:8px;">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="${isExceeded ? '#dc2626' : '#6366f1'}" stroke-width="2"><path d="M4 22h14a2 2 0 0 0 2-2V7.5L14.5 2H6a2 2 0 0 0-2 2v4"/><polyline points="14 2 14 8 20 8"/><path d="M2 15h10"/><path d="m9 18 3-3-3-3"/></svg>
                        <span style="font-size:13px; font-weight:600; color:#334155;">Knowledge Base Storage Quota</span>
                    </div>
                    <div style="font-size:13px; font-weight:700; color:${isExceeded ? '#dc2626' : '#0f172a'};">
                        ${usedFormatted} / ${limitFormatted} ${isUnlimited ? '' : `(${pct}%)`}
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
                            Storage limit reached (${limitFormatted}). Upgrade your subscription to add more files or crawl web pages.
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
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                <polyline points="17 8 12 3 7 8"/>
                                <line x1="12" y1="3" x2="12" y2="15"/>
                            </svg>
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
                                PDF, DOCX, DOC, TXT, MD, CSV, XLSX, XLS, HTML, JSON • Maximum 1 MB
                            </small>

                        </div>

                        <input
                            type="file"
                            id="documentFile"
                            name="document"
                            accept=".pdf,.docx,.doc,.txt,.md,.csv,.xlsx,.xls,.html,.htm,.json"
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
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <circle cx="11" cy="11" r="8"/>
                                    <line x1="21" y1="21" x2="16.65" y2="16.65"/>
                                </svg>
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
                                <th>Size</th>
                                <th>Status</th>
                                <th>Created</th>
                                <th>Actions</th>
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
                const maxFormatted = currentStorageQuota?.max_file_size_formatted || (currentStorageQuota?.limit_mb ? (currentStorageQuota.limit_mb + ' MB') : '1 MB');
                selectedFileName.textContent =
                    `PDF, TXT or MD • Maximum ${maxFormatted}`;

                return;

            }

            selectedFileName.textContent =
                `${file.name} • ${formatFileSize(file.size)}`;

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

            // Check current plan quotas & limitations
            if (currentStorageQuota) {
                const maxFileBytes = currentStorageQuota.max_file_size_bytes || (currentStorageQuota.limit_mb ? currentStorageQuota.limit_mb * 1024 * 1024 : 1024 * 1024);
                const maxFileFormatted = currentStorageQuota.max_file_size_formatted || formatFileSize(maxFileBytes);
                const planName = currentStorageQuota.plan_name || 'Free';

                // Check 1: Quota fully exhausted or subscription inactive
                if (!currentStorageQuota.allowed || (currentStorageQuota.remaining_bytes !== undefined && currentStorageQuota.remaining_bytes <= 0 && !currentStorageQuota.is_unlimited)) {
                    setUploadStatus(
                        `Storage limit reached (${currentStorageQuota.limit_formatted || '1 MB'}). Upgrade your plan or delete existing documents to upload new files.`,
                        'error'
                    );
                    fileInput.value = '';
                    updateSelectedFile(null);
                    return;
                }

                // Check 2: Single file size exceeds plan's single file limit
                if (!currentStorageQuota.is_unlimited && file.size > maxFileBytes) {
                    setUploadStatus(
                        `File size (${formatFileSize(file.size)}) exceeds your ${planName} plan limit of ${maxFileFormatted}.`,
                        'error'
                    );
                    fileInput.value = '';
                    updateSelectedFile(null);
                    return;
                }

                // Check 3: File size exceeds remaining storage capacity
                if (!currentStorageQuota.is_unlimited && currentStorageQuota.remaining_bytes !== undefined && file.size > currentStorageQuota.remaining_bytes) {
                    const remainingFormatted = currentStorageQuota.remaining_formatted || formatFileSize(currentStorageQuota.remaining_bytes);
                    setUploadStatus(
                        `Uploading this file would exceed your storage quota. You only have ${remainingFormatted} remaining of your ${currentStorageQuota.limit_formatted || '1 MB'} limit.`,
                        'error'
                    );
                    fileInput.value = '';
                    updateSelectedFile(null);
                    return;
                }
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

                    const action = button.dataset.action;
                    const docId = Number(button.dataset.documentId);

                    if (action === 'view') {
                        openViewDocumentModal(docId);
                    } else if (action === 'edit') {
                        openEditDocumentModal(docId);
                    } else if (action === 'retry') {
                        retryDocument(docId, button);
                    } else if (action === 'delete') {
                        deleteDocument(docId);
                    }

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

            const activeStatuses = ['uploaded', 'extracting', 'extracted', 'chunking', 'embedding', 'indexing', 'processing', 'pending'];
            const statusClass =
                status === 'indexed' || status === 'ready'
                    ? 'indexed'
                    : activeStatuses.includes(status)
                        ? 'processing'
                        : (status === 'failed' || status === 'partially_failed')
                            ? 'failed'
                            : '';

            const retryButtonHtml = (status === 'failed' || status === 'partially_failed')
                ? `<button
                        type="button"
                        class="document-btn document-view-btn"
                        data-action="retry"
                        data-document-id="${Number(doc.id)}"
                        title="Retry Document Ingestion"
                    >
                        <span>↻ Retry</span>
                    </button>`
                : '';

            const progressPct = Number(doc.progress_percent || (status === 'indexed' ? 100 : 0));
            const chunkCount = Number(doc.indexed_chunks || doc.chunk_count || 0);
            const expectedChunks = Number(doc.expected_chunks || chunkCount);
            const totalChars = Number(doc.total_chars || 0);
            const statsSubline = (status === 'indexed' && chunkCount > 0)
                ? `<div style="font-size:11px;color:#475569;margin-top:3px;">${chunkCount}${expectedChunks > 0 ? '/' + expectedChunks : ''} chunks${totalChars > 0 ? ' • ' + totalChars.toLocaleString() + ' chars' : ''}</div>`
                : (activeStatuses.includes(status)
                    ? `<div style="font-size:11px;color:#4f46e5;margin-top:3px;">${progressPct}% complete...</div>`
                    : '');

            const errorMessageHtml = ((status === 'failed' || status === 'partially_failed') && doc.error_message)
                ? `<div style="font-size:11px;color:#b91c1c;margin-top:4px;max-width:260px;line-height:1.35;">${escapeHtml(doc.error_message)}</div>`
                : '';


            row.innerHTML = `

                <td>
                    <div class="document-name">
                        ${escapeHtml(doc.name)}
                    </div>
                </td>

                <td>
                    ${escapeHtml(doc.file_type || 'Document')}
                </td>

                <td>
                    <span class="document-size-badge">
                        ${escapeHtml(doc.file_size_formatted || '0 KB')}
                    </span>
                </td>

                <td>
                    <span class="document-status ${statusClass}">
                        ${escapeHtml(doc.status)}
                    </span>
                    ${statsSubline}
                    ${errorMessageHtml}
                </td>

                <td>
                    ${escapeHtml(doc.created_at)}
                </td>

                <td>
                    <div class="document-actions-cell">
                        ${retryButtonHtml}
                        <button
                            type="button"
                            class="document-btn document-view-btn"
                            data-action="view"
                            data-document-id="${Number(doc.id)}"
                            title="View Document Details & Content"
                        >
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                                <circle cx="12" cy="12" r="3"></circle>
                            </svg>
                            <span>View</span>
                        </button>
                        <button
                            type="button"
                            class="document-btn document-view-btn"
                            data-action="edit"
                            data-document-id="${Number(doc.id)}"
                            title="Edit Document"
                        >
                            <span>Edit</span>
                        </button>
                        <button
                            type="button"
                            class="document-btn document-delete-btn"
                            data-action="delete"
                            data-document-id="${Number(doc.id)}"
                            title="Delete Document"
                        >
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <polyline points="3 6 5 6 21 6"></polyline>
                                <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                            </svg>
                            <span>Delete</span>
                        </button>
                    </div>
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

        if (documentsPollTimer) {
            clearTimeout(documentsPollTimer);
            documentsPollTimer = null;
        }
        const hasPending = loadedDocuments.some(doc =>
            ['uploaded', 'extracting', 'extracted', 'chunking', 'embedding', 'indexing', 'processing', 'pending'].includes(String(doc.status || '').toLowerCase())
        );
        if (hasPending) {
            documentsPollTimer = setTimeout(() => {
                loadDocuments().catch(() => {});
            }, 2500);
        }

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


        if (currentStorageQuota) {
            const maxFileBytes = currentStorageQuota.max_file_size_bytes || (currentStorageQuota.limit_mb ? currentStorageQuota.limit_mb * 1024 * 1024 : 1024 * 1024);
            const maxFileFormatted = currentStorageQuota.max_file_size_formatted || formatFileSize(maxFileBytes);
            const planName = currentStorageQuota.plan_name || 'Free';

            if (!currentStorageQuota.allowed || (currentStorageQuota.remaining_bytes !== undefined && currentStorageQuota.remaining_bytes <= 0 && !currentStorageQuota.is_unlimited)) {
                setUploadStatus(
                    `Storage limit reached (${currentStorageQuota.limit_formatted || '1 MB'}). Upgrade your plan or delete existing documents to upload new files.`,
                    'error'
                );
                return;
            }

            if (!currentStorageQuota.is_unlimited && file.size > maxFileBytes) {
                setUploadStatus(
                    `File size (${formatFileSize(file.size)}) exceeds your ${planName} plan limit of ${maxFileFormatted}.`,
                    'error'
                );
                return;
            }

            if (!currentStorageQuota.is_unlimited && currentStorageQuota.remaining_bytes !== undefined && file.size > currentStorageQuota.remaining_bytes) {
                const remainingFormatted = currentStorageQuota.remaining_formatted || formatFileSize(currentStorageQuota.remaining_bytes);
                setUploadStatus(
                    `Uploading this file would exceed your storage quota. You only have ${remainingFormatted} remaining of your ${currentStorageQuota.limit_formatted || '1 MB'} limit.`,
                    'error'
                );
                return;
            }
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
        document.body.style.overflow = 'hidden';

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
        document.body.style.overflow = '';

    }


    async function retryDocument(documentId, triggerButton) {
        if (!documentId) {
            return;
        }

        if (triggerButton) {
            triggerButton.disabled = true;
            triggerButton.textContent = 'Retrying...';
        }

        try {
            const response = await fetch('/api/knowledge/retry.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    document_id: Number(documentId)
                })
            });

            const data = await response.json().catch(() => ({}));
            await loadDocuments();

            if (!response.ok || !data.success) {
                setUploadStatus(data.error || 'Document retry failed.', 'error');
            } else {
                setUploadStatus(
                    `Document "${data.name || ''}" re-indexed successfully (${data.chunks || 1} vectors).`,
                    'success'
                );
            }
        } catch (err) {
            setUploadStatus(err.message || 'Retry failed.', 'error');
        } finally {
            if (triggerButton && triggerButton.isConnected) {
                triggerButton.disabled = false;
                triggerButton.innerHTML = '<span>↻ Retry</span>';
            }
        }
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

    let currentViewingDoc = null;

    async function openViewDocumentModal(documentId) {
        if (!documentId) return;

        const modal = document.getElementById('viewDocumentModal');
        const modalTitle = document.getElementById('viewDocumentModalTitle');
        const metaBox = document.getElementById('viewDocumentMeta');
        const info = document.getElementById('viewDocumentInfo');
        const contentPre = document.getElementById('viewDocumentContent');
        const charCount = document.getElementById('viewDocCharCount');
        const downloadBtn = document.getElementById('downloadDocFileBtn');
        const copyBtn = document.getElementById('copyDocContentBtn');
        const copyLabel = document.getElementById('copyDocTextLabel');

        if (!modal) return;

        currentViewingDoc = null;
        if (modalTitle) modalTitle.textContent = 'Document Viewer';
        if (metaBox) metaBox.innerHTML = '<span class="meta-pill">Loading document details...</span>';
        if (info) info.textContent = 'Retrieving document from server...';
        if (contentPre) contentPre.textContent = 'Loading content...';
        if (charCount) charCount.textContent = '0 characters';
        if (downloadBtn) {
            downloadBtn.style.display = 'none';
            downloadBtn.href = '#';
        }
        if (copyBtn) copyBtn.disabled = true;
        if (copyLabel) copyLabel.textContent = 'Copy Text';

        modal.hidden = false;
        modal.style.display = 'flex';
        document.body.style.overflow = 'hidden';
        if (contentPre) contentPre.scrollTop = 0;

        try {
            const res = await fetch(`/api/knowledge/view.php?document_id=${documentId}`, {
                method: 'GET',
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });

            const data = await res.json();
            if (!res.ok || !data.success || !data.document) {
                throw new Error(data.error || 'Failed to load document content.');
            }

            const doc = data.document;
            currentViewingDoc = doc;

            if (modalTitle) modalTitle.textContent = doc.name;

            if (metaBox) {
                metaBox.innerHTML = `
                    <span class="meta-pill meta-pill-primary">${escapeHtml(doc.bot_name || 'AI Agent')}</span>
                    <span class="meta-pill">${escapeHtml(doc.file_type || doc.extension || 'Document')}</span>
                    <span class="meta-pill">${escapeHtml(doc.file_size_formatted || '0 KB')}</span>
                    <span class="meta-pill meta-pill-success">${escapeHtml(doc.status)}</span>
                    <span class="meta-pill">${escapeHtml(doc.created_at)}</span>
                `;
            }

            if (info) {
                info.textContent = doc.is_truncated
                    ? 'Showing first 60,000 characters (truncated preview for performance)'
                    : 'Full content extract';
            }

            if (contentPre) {
                contentPre.textContent = doc.content || '[Empty document content]';
                contentPre.scrollTop = 0;
            }

            if (charCount) {
                charCount.textContent = `${(doc.content || '').length} characters`;
            }

            if (downloadBtn) {
                downloadBtn.href = doc.download_url;
                downloadBtn.style.display = 'inline-flex';
            }

            if (copyBtn) {
                copyBtn.disabled = false;
            }

        } catch (err) {
            console.error('Error viewing document:', err);
            if (info) info.textContent = 'Error loading document';
            if (contentPre) contentPre.textContent = `Unable to load document content: ${err.message}`;
        }
    }

    function closeViewDocumentModal() {
        const modal = document.getElementById('viewDocumentModal');
        if (modal) {
            modal.hidden = true;
            modal.style.display = 'none';
        }
        document.body.style.overflow = '';
        currentViewingDoc = null;
    }

    function initViewDocumentModal() {
        const closeBtn = document.getElementById('closeViewDocumentModalBtn');
        const footerCloseBtn = document.getElementById('closeViewDocBtn');
        const backdrop = document.querySelector('[data-view-document-modal-close]');
        const copyBtn = document.getElementById('copyDocContentBtn');
        const copyLabel = document.getElementById('copyDocTextLabel');

        if (closeBtn) closeBtn.addEventListener('click', closeViewDocumentModal);
        if (footerCloseBtn) footerCloseBtn.addEventListener('click', closeViewDocumentModal);
        if (backdrop) backdrop.addEventListener('click', closeViewDocumentModal);

        if (copyBtn) {
            copyBtn.addEventListener('click', async () => {
                if (!currentViewingDoc || !currentViewingDoc.content) return;
                try {
                    await navigator.clipboard.writeText(currentViewingDoc.content);
                    if (copyLabel) copyLabel.textContent = 'Copied!';
                    setTimeout(() => {
                        if (copyLabel) copyLabel.textContent = 'Copy Text';
                    }, 2000);
                } catch (e) {
                    console.error('Clipboard copy failed:', e);
                }
            });
        }

        // Global Esc key listener for modals
        window.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                closeViewDocumentModal();
                closeDeleteDocumentModal();
            }
        });
    }

    async function init() {

        setPageLoading(
            'Loading Knowledge Base...'
        );

        try {
            initDeleteDocumentModal();
            initViewDocumentModal();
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

    async function openEditDocumentModal(documentId) {
        if (!documentId) return;
        const modal = document.getElementById('editDocumentModal');
        const idInput = document.getElementById('editDocumentId');
        const nameInput = document.getElementById('editDocumentName');
        const contentGroup = document.getElementById('editDocumentContentGroup');
        const contentInput = document.getElementById('editDocumentContent');
        const binaryNote = document.getElementById('editDocumentBinaryNote');
        const errorBox = document.getElementById('editDocumentError');
        const saveBtn = document.getElementById('saveEditDocumentBtn');
        if (!modal) return;

        if (errorBox) { errorBox.hidden = true; errorBox.textContent = ''; }
        if (idInput) idInput.value = String(documentId);
        if (nameInput) nameInput.value = '';
        if (contentInput) contentInput.value = 'Loading...';
        if (saveBtn) saveBtn.disabled = true;

        modal.hidden = false;
        modal.style.display = 'flex';
        document.body.style.overflow = 'hidden';

        try {
            const res = await fetch(`/api/knowledge/view.php?document_id=${documentId}`, {
                method: 'GET',
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });
            const data = await res.json();
            if (!res.ok || !data.success || !data.document) {
                throw new Error(data.error || 'Failed to load document.');
            }
            const doc = data.document;
            if (nameInput) nameInput.value = doc.name || '';
            const editable = Boolean(doc.is_editable);
            if (contentGroup) contentGroup.hidden = !editable;
            if (binaryNote) binaryNote.hidden = editable;
            if (contentInput) {
                contentInput.value = editable ? (doc.content || '') : '';
                contentInput.disabled = !editable;
            }
            if (saveBtn) saveBtn.disabled = false;
        } catch (err) {
            if (errorBox) {
                errorBox.hidden = false;
                errorBox.textContent = err.message || 'Unable to load document for editing.';
            }
        }
    }

    function closeEditDocumentModal() {
        const modal = document.getElementById('editDocumentModal');
        if (modal) {
            modal.hidden = true;
            modal.style.display = 'none';
            document.body.style.overflow = '';
        }
    }

    document.addEventListener('click', (e) => {
        if (e.target && e.target.closest && e.target.closest('[data-edit-document-modal-close]')) {
            closeEditDocumentModal();
        }
    });

    const editForm = document.getElementById('editDocumentForm');
    if (editForm) {
        editForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const docId = Number(document.getElementById('editDocumentId')?.value || 0);
            const name = String(document.getElementById('editDocumentName')?.value || '').trim();
            const contentInput = document.getElementById('editDocumentContent');
            const contentGroup = document.getElementById('editDocumentContentGroup');
            const errorBox = document.getElementById('editDocumentError');
            const saveBtn = document.getElementById('saveEditDocumentBtn');

            if (!docId || !name) return;
            if (errorBox) { errorBox.hidden = true; errorBox.textContent = ''; }
            if (saveBtn) { saveBtn.disabled = true; saveBtn.textContent = 'Saving & Re-Indexing...'; }

            try {
                const csrfMeta = document.querySelector('meta[name="csrf-token"]');
                const csrfToken = window.CSRF_TOKEN || (csrfMeta ? csrfMeta.getAttribute('content') : '') || '';
                const payload = { document_id: docId, name, csrf_token: csrfToken };
                if (contentGroup && !contentGroup.hidden && contentInput && !contentInput.disabled) {
                    payload.content = contentInput.value;
                }

                const res = await fetch('/api/knowledge/edit.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-Token': csrfToken
                    },
                    body: JSON.stringify(payload)
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    throw new Error(data.error || 'Failed to update document.');
                }
                closeEditDocumentModal();
                await loadDocuments();
            } catch (err) {
                if (errorBox) {
                    errorBox.hidden = false;
                    errorBox.textContent = err.message || 'Failed to update document.';
                }
            } finally {
                if (saveBtn) { saveBtn.disabled = false; saveBtn.textContent = 'Save & Re-Index'; }
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

})();















