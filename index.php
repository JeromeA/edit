<?php
declare(strict_types=1);

// Each named document has its own temporary edit log. A separate lock file
// keeps reads and atomic replacements synchronized across PHP workers.
function syncDocument(string $name): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        return;
    }

    $lock = null;
    $temporary = null;
    try {
        $request = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($request)
            || !array_key_exists('epoch', $request)
            || ($request['epoch'] !== null && !is_string($request['epoch']))
            || !is_int($request['revision'] ?? null)
            || $request['revision'] < 0
            || !is_array($request['edits'] ?? null)
            || !array_is_list($request['edits'])) {
            throw new InvalidArgumentException('Invalid sync request');
        }

        $documentKey = $name === '' ? __FILE__ : __FILE__ . "\0" . $name;
        $path = sys_get_temp_dir() . '/edit-' . hash('sha256', $documentKey);
        $lock = fopen($path . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock document');
        }
        $changed = !is_file($path . '.json');
        $state = $changed
            ? ['epoch' => bin2hex(random_bytes(16)), 'edits' => [], 'clocks' => [], 'language' => 'plaintext']
            : json_decode(file_get_contents($path . '.json'), true, 512, JSON_THROW_ON_ERROR);

        $sameEpoch = $request['epoch'] === $state['epoch'];
        $revision = $sameEpoch ? $request['revision'] : 0;
        if ($revision > count($state['edits'])) {
            throw new InvalidArgumentException('Invalid revision');
        }

        if ($sameEpoch && $request['edits']) {
            $known = array_column($state['edits'], 'id');
            $known = array_fill_keys($known, true);
            foreach ($request['edits'] as $edit) {
                validateEdit($edit);
                // Retries can include edits committed before the connection failed.
                if (!isset($known[$edit['id']])) {
                    [$actor, $start] = explode(':', $edit['id']);
                    $start = (int) $start;
                    if ($start <= ($state['clocks'][$actor] ?? 0)) {
                        throw new InvalidArgumentException('Overlapping character IDs');
                    }
                    $length = preg_match_all('/./us', $edit['text']);
                    $state['clocks'][$actor] = $start + max(0, $length - 1);
                    if (isset($edit['language'])) {
                        $state['language'] = $edit['language'];
                    }
                    $state['edits'][] = $edit;
                    $known[$edit['id']] = true;
                    $changed = true;
                }
            }
        }

        if ($changed) {
            $json = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $temporary = tempnam(sys_get_temp_dir(), 'edit-');
            if ($temporary === false
                || file_put_contents($temporary, $json) !== strlen($json)
                || !rename($temporary, $path . '.json')) {
                throw new RuntimeException('Cannot save document');
            }
            $temporary = null;
        }

        echo json_encode([
            'epoch' => $state['epoch'],
            'revision' => count($state['edits']),
            'edits' => array_slice($state['edits'], $revision),
            'language' => $state['language'] ?? 'plaintext',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    } catch (InvalidArgumentException | JsonException $error) {
        http_response_code(400);
        echo '{"error":"Invalid sync request"}';
    } catch (Throwable $error) {
        http_response_code(500);
        error_log($error->getMessage());
        echo '{"error":"Cannot synchronize document"}';
    } finally {
        if (is_string($temporary) && is_file($temporary)) {
            unlink($temporary);
        }
        if (is_resource($lock)) {
            fclose($lock);
        }
    }
}

function isCharacterId(mixed $id): bool
{
    return is_string($id)
        && preg_match('/\A[a-f0-9]{32}:[1-9][0-9]{0,15}\z/', $id) === 1
        && (int) substr($id, 33) <= 9007199254740991;
}

function validateEdit(mixed $edit): void
{
    if (!is_array($edit)
        || !isCharacterId($edit['id'] ?? null)
        || !array_key_exists('after', $edit)
        || ($edit['after'] !== '' && !isCharacterId($edit['after']))
        || !is_string($edit['text'] ?? null)
        || str_contains($edit['text'], "\r")
        || !is_array($edit['removed'] ?? null)
        || !array_is_list($edit['removed'])
        || ($edit['text'] === '' && !$edit['removed'] && !isset($edit['language']))
        || (int) substr($edit['id'], 33) + strlen($edit['text']) > 9007199254740991) {
        throw new InvalidArgumentException('Invalid edit');
    }
    // Language identifiers from the bundled Highlight.js build.
    if (array_key_exists('language', $edit) && !in_array($edit['language'], [
        'bash', 'c', 'cpp', 'csharp', 'css', 'diff', 'go', 'graphql', 'ini',
        'java', 'javascript', 'json', 'kotlin', 'less', 'lua', 'makefile',
        'markdown', 'objectivec', 'perl', 'php', 'php-template', 'plaintext',
        'python', 'python-repl', 'r', 'ruby', 'rust', 'scss', 'shell', 'sql',
        'swift', 'typescript', 'vbnet', 'wasm', 'xml', 'yaml',
    ], true)) {
        throw new InvalidArgumentException('Invalid language');
    }
    foreach ($edit['removed'] as $id) {
        if (!isCharacterId($id)) {
            throw new InvalidArgumentException('Invalid character ID');
        }
    }
}

$name = $_GET['name'] ?? '';
if (!is_string($name) || preg_match('//u', $name) !== 1) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Invalid editor name');
}
if (isset($_GET['sync'])) {
    syncDocument($name);
    exit;
}
$escapedName = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>edit<?= $name === '' ? '' : ' — ' . $escapedName ?></title>
    <link rel="stylesheet" href="vendor/highlight.js/github.min.css">
    <style>
        html, body {
            width: 100%;
            height: 100%;
            margin: 0;
            overflow: hidden;
        }
        body {
            display: flex;
            flex-direction: column;
        }
        #toolbar {
            display: flex;
            flex: none;
            align-items: center;
            gap: 8px;
            padding: 8px 12px;
            border-bottom: 1px solid #d0d5db;
            background: #f0f2f4;
            color: #202124;
            font: 14px/1.4 system-ui, sans-serif;
        }
        #language {
            min-width: 0;
            max-width: 100%;
            padding: 4px 8px;
            border: 1px solid #aeb5bd;
            border-radius: 4px;
            background: #fff;
            color: inherit;
            font: inherit;
        }
        #editor-name {
            margin-left: auto;
            min-width: 0;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            font-weight: 600;
        }
        #editor-pane {
            position: relative;
            flex: 1;
            min-height: 0;
            min-width: 0;
            background: #fff;
        }
        #document, #highlight-text {
            box-sizing: border-box;
            margin: 0;
            padding: 8px;
            border: 0;
            color: #202124;
            font: 16px/1.5 monospace;
            font-variant-ligatures: none;
            letter-spacing: normal;
            tab-size: 4;
            white-space: pre;
            overflow-wrap: normal;
            word-break: normal;
        }
        #document {
            position: relative;
            display: block;
            width: 100%;
            height: 100%;
            border-radius: 0;
            outline: none;
            resize: none;
            overflow: auto;
            background: #fff;
            caret-color: #202124;
        }
        #highlight-viewport {
            position: absolute;
            top: 0;
            left: 0;
            overflow: hidden;
            pointer-events: none;
            visibility: hidden;
        }
        #highlight-text {
            width: max-content;
            min-width: 100%;
        }
        #highlight-code {
            font: inherit;
            letter-spacing: inherit;
            white-space: inherit;
        }
        #editor-pane.highlighting #highlight-viewport {
            visibility: visible;
        }
        #editor-pane.highlighting #document {
            background: transparent;
            color: transparent;
        }
        #editor-pane.highlighting #document::selection {
            background: #b7d7ff;
            color: #202124;
        }
        @media (forced-colors: active) {
            #editor-pane.highlighting #highlight-viewport {
                visibility: hidden;
            }
            #editor-pane.highlighting #document {
                background: Canvas;
                color: CanvasText;
                caret-color: CanvasText;
            }
        }
        #status {
            position: fixed;
            right: 12px;
            bottom: 12px;
            padding: 6px 10px;
            border-radius: 4px;
            background: #202124;
            color: #fff;
            font: 13px/1.4 sans-serif;
            pointer-events: none;
        }
    </style>
</head>
<body>
<header id="toolbar">
    <label for="language">Syntax highlighting</label>
    <select id="language" disabled>
        <option value="plaintext">Plain text</option>
    </select>
    <span id="editor-name" dir="auto" title="<?= $escapedName ?>"<?= $name === '' ? ' hidden' : '' ?>><?= $escapedName ?></span>
</header>
<main id="editor-pane">
    <div id="highlight-viewport" aria-hidden="true">
        <pre id="highlight-text"><code id="highlight-code"></code></pre>
    </div>
    <textarea id="document" aria-label="Shared text" wrap="off" spellcheck="false"
              autocapitalize="off" autocomplete="off" autocorrect="off" readonly></textarea>
</main>
<div id="status" role="status">Connecting…</div>
<script src="vendor/highlight.js/highlight.min.js"></script>
<script>
    'use strict';

    const editor = document.getElementById('document');
    const status = document.getElementById('status');
    const language = document.getElementById('language');
    const editorPane = document.getElementById('editor-pane');
    const highlightViewport = document.getElementById('highlight-viewport');
    const highlightText = document.getElementById('highlight-text');
    const highlightCode = document.getElementById('highlight-code');
    const queryEditorName = <?= json_encode($name, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;

    function nameFromLocation() {
        const fragment = location.hash.slice(1);
        if (fragment === '') {
            return queryEditorName;
        }
        try {
            return decodeURIComponent(fragment);
        } catch {
            return fragment;
        }
    }

    const editorName = nameFromLocation();
    const editorNameLabel = document.getElementById('editor-name');
    editorNameLabel.textContent = editorName;
    editorNameLabel.title = editorName;
    editorNameLabel.hidden = editorName === '';
    document.title = editorName === '' ? 'edit' : 'edit — ' + editorName;
    window.addEventListener('hashchange', () => {
        if (nameFromLocation() !== editorName) {
            // Fragment navigation doesn't normally load a new page. Reload
            // so the new document gets its own synchronization state.
            location.reload();
        }
    });

    let highlightFrame = null;

    // Keep the native textarea as the editable surface. The highlighted
    // copy is only a visual layer and follows the textarea's scrolling.
    function syncHighlightScroll() {
        if (!editorPane.classList.contains('highlighting')) {
            return;
        }
        highlightViewport.style.width = editor.clientWidth + 'px';
        highlightViewport.style.height = editor.clientHeight + 'px';
        highlightText.style.transform =
            'translate(' + (-editor.scrollLeft) + 'px, ' + (-editor.scrollTop) + 'px)';
    }

    function renderHighlight() {
        highlightFrame = null;
        if (language.value === 'plaintext' || !window.hljs || composing) {
            editorPane.classList.remove('highlighting');
            highlightCode.textContent = '';
            return;
        }
        const text = editor.value;
        try {
            highlightCode.innerHTML = hljs.highlight(text, {
                language: language.value,
                ignoreIllegals: true,
            }).value;
        } catch {
            editorPane.classList.remove('highlighting');
            highlightCode.textContent = '';
            return;
        }
        // A final empty line must occupy a line in the visual layer too.
        if (!text || text.endsWith('\n')) {
            highlightCode.append(' ');
        }
        editorPane.classList.add('highlighting');
        syncHighlightScroll();
    }

    function scheduleHighlight() {
        if (highlightFrame === null) {
            highlightFrame = requestAnimationFrame(renderHighlight);
        }
    }

    if (window.hljs) {
        const languages = hljs.listLanguages()
            .filter(id => id !== 'plaintext')
            .map(id => ({
                id,
                name: id === 'php' ? 'PHP' : hljs.getLanguage(id).name || id,
            }))
            .sort((a, b) => a.name.localeCompare(b.name));
        for (const {id, name} of languages) {
            language.add(new Option(name, id));
        }
    }
    language.addEventListener('change', () => recordLanguage(language.value));
    editor.addEventListener('scroll', syncHighlightScroll);
    new ResizeObserver(syncHighlightScroll).observe(editor);

    const endpoint = new URL(location.href);
    // URL fragments stay in the browser. Send the selected name as a query
    // parameter on sync requests so PHP can locate the matching edit log.
    endpoint.hash = '';
    if (editorName === '') {
        endpoint.searchParams.delete('name');
    } else {
        endpoint.searchParams.set('name', editorName);
    }
    endpoint.searchParams.set('sync', '1');
    const actor = Array.from(crypto.getRandomValues(new Uint8Array(16)),
        byte => byte.toString(16).padStart(2, '0')).join('');

    // Replicated growable array (RGA). Each Unicode code point has a stable
    // ID. Deleted characters remain as anchors for concurrent insertions.
    // Siblings are ordered by descending logical clock, then by actor ID.
    let clock = 0;
    const children = new Map();
    const deleted = new Set();
    const applied = new Set();
    let visible = [];

    function applyEdit(edit) {
        if (applied.has(edit.id)) {
            return;
        }
        applied.add(edit.id);
        for (const id of edit.removed) {
            deleted.add(id);
        }

        const [author, start] = edit.id.split(':');
        let next = Number(start);
        let after = edit.after;
        clock = Math.max(clock, next);
        for (const character of edit.text) {
            const node = {id: author + ':' + next, author, clock: next, character};
            let siblings = children.get(after);
            if (!siblings) {
                siblings = [];
                children.set(after, siblings);
            }
            siblings.push(node);
            siblings.sort((a, b) => b.clock - a.clock ||
                (a.author < b.author ? 1 : a.author > b.author ? -1 : 0));
            after = node.id;
            clock = Math.max(clock, next++);
        }
    }

    function resetDocument() {
        children.clear();
        deleted.clear();
        applied.clear();
        visible = [];
    }

    function selectionAnchor(offset) {
        if (offset === 0) {
            return {id: '', offset: 0};
        }
        for (const node of visible) {
            if (offset <= node.character.length) {
                return {id: node.id, offset};
            }
            offset -= node.character.length;
        }
        return {id: '', offset: 0};
    }

    function rebuildVisible(anchors = []) {
        const positions = anchors.map(() => 0);
        const result = [];
        const stack = [...(children.get('') || [])].reverse();
        let offset = 0;

        // An iterative traversal also handles long pasted strings.
        while (stack.length) {
            const node = stack.pop();
            const length = deleted.has(node.id) ? 0 : node.character.length;
            for (let i = 0; i < anchors.length; i++) {
                if (anchors[i].id === node.id) {
                    positions[i] = offset + Math.min(length, anchors[i].offset);
                }
            }
            if (length) {
                result.push(node);
                offset += length;
            }
            const descendants = children.get(node.id) || [];
            for (let i = descendants.length - 1; i >= 0; i--) {
                stack.push(descendants[i]);
            }
        }
        visible = result;
        return positions;
    }

    function renderRemote(edits) {
        const anchors = [
            selectionAnchor(editor.selectionStart),
            selectionAnchor(editor.selectionEnd),
        ];
        const direction = editor.selectionDirection;
        const top = editor.scrollTop;
        const left = editor.scrollLeft;
        for (const edit of edits) {
            applyEdit(edit);
        }
        const positions = rebuildVisible(anchors);
        const text = visible.map(node => node.character).join('');
        if (editor.value !== text) {
            editor.value = text;
            editor.setSelectionRange(positions[0], positions[1], direction);
            editor.scrollTop = top;
            editor.scrollLeft = left;
            scheduleHighlight();
        }
    }

    let epoch = null;
    let revision = 0;
    let pending = [];
    let timer;
    let syncing = false;
    let composing = false;
    let resumeSync = null;
    let beforeEdit = null;

    function schedule(delay) {
        clearTimeout(timer);
        if (!syncing && !composing) {
            timer = setTimeout(sync, delay);
        }
    }

    function captureSelection(inputType) {
        const start = Array.from(editor.value.slice(0, editor.selectionStart)).length;
        const end = Array.from(editor.value.slice(0, editor.selectionEnd)).length;
        beforeEdit = {start, end, inputType};
    }

    function recordInput() {
        scheduleHighlight();
        const old = visible.map(node => node.character);
        const text = Array.from(editor.value.toWellFormed ?
            editor.value.toWellFormed() : editor.value);
        const commonLength = Math.min(old.length, text.length);
        let prefix = 0;
        let suffix = 0;
        while (prefix < commonLength && old[prefix] === text[prefix]) {
            prefix++;
        }
        while (suffix < commonLength &&
            old[old.length - suffix - 1] === text[text.length - suffix - 1]) {
            suffix++;
        }

        // Identical neighboring characters can make the edited position
        // ambiguous. Use the user's old selection to resolve that ambiguity.
        if (prefix + suffix > commonLength && beforeEdit) {
            let preferred = beforeEdit.start;
            if (beforeEdit.start === beforeEdit.end &&
                beforeEdit.inputType.endsWith('Backward')) {
                preferred -= Math.max(0, old.length - text.length);
            }
            prefix = Math.max(commonLength - suffix, Math.min(prefix, preferred));
        }
        beforeEdit = null;
        suffix = Math.min(suffix, commonLength - prefix);

        const removed = visible.slice(prefix, old.length - suffix).map(node => node.id);
        const inserted = text.slice(prefix, text.length - suffix).join('');
        if (!removed.length && !inserted) {
            return;
        }
        const edit = {
            id: actor + ':' + (++clock),
            after: prefix ? visible[prefix - 1].id : '',
            text: inserted,
            removed,
        };
        applyEdit(edit);
        rebuildVisible();
        pending.push(edit);
        schedule(0);
    }

    function recordLanguage(value) {
        const edit = {
            id: actor + ':' + (++clock),
            after: '',
            text: '',
            removed: [],
            language: value,
        };
        applyEdit(edit);
        pending.push(edit);
        scheduleHighlight();
        schedule(0);
    }

    async function sync() {
        syncing = true;
        const submitted = pending.slice();
        let delay = 250;
        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({epoch, revision, edits: submitted}),
                cache: 'no-store',
                signal: AbortSignal.timeout(10000),
            });
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            const update = await response.json();

            // Avoid replacing the textarea during an IME composition.
            if (composing) {
                await new Promise(resolve => { resumeSync = resolve; });
            }
            if (update.epoch !== epoch) {
                const draft = pending.some(edit => edit.text || edit.removed.length) ? editor.value : '';
                const draftLanguage = pending.reduce((value, edit) => edit.language ?? value, null);
                resetDocument();
                pending = [];
                renderRemote(update.edits);
                // If temporary server state was lost while editing offline,
                // recover the local draft in the new shared document.
                if (draft) {
                    editor.value += draft;
                    recordInput();
                }
                if (draftLanguage !== null) {
                    recordLanguage(draftLanguage);
                }
            } else {
                pending.splice(0, submitted.length);
                if (update.edits.some(edit => !applied.has(edit.id))) {
                    renderRemote(update.edits);
                }
            }
            epoch = update.epoch;
            revision = update.revision;

            // The last language edit accepted by the server wins. Keep any
            // newer local choice visible until its own request is acknowledged.
            const selectedLanguage = pending.reduce((value, edit) => edit.language ?? value,
                update.language ?? 'plaintext');
            if (language.value !== selectedLanguage) {
                language.value = selectedLanguage;
                if (!language.value) {
                    language.value = 'plaintext';
                }
                scheduleHighlight();
            }
            editor.readOnly = false;
            language.disabled = !window.hljs;
            status.hidden = true;
            if (pending.length) {
                delay = 0;
            }
        } catch (error) {
            status.textContent = 'Disconnected · retrying…';
            status.hidden = false;
            delay = 1000;
        } finally {
            syncing = false;
            schedule(delay);
        }
    }

    editor.addEventListener('beforeinput', event => {
        if (!composing) {
            captureSelection(event.inputType || '');
        }
    });
    editor.addEventListener('input', event => {
        if (!composing && !event.isComposing) {
            recordInput();
        }
    });
    editor.addEventListener('compositionstart', () => {
        captureSelection('');
        composing = true;
        clearTimeout(timer);
        scheduleHighlight();
    });
    editor.addEventListener('compositionend', () => {
        setTimeout(() => {
            composing = false;
            recordInput();
            if (resumeSync) {
                const resume = resumeSync;
                resumeSync = null;
                resume();
            }
            schedule(0);
        }, 0);
    });
    scheduleHighlight();
    schedule(0);
</script>
</body>
</html>
