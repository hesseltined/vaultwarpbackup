/**
 * Purpose: Tabs, remote-storage panels, connection tests, and job polling.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-12-12
 * Version: 1.4.20
 */
(function () {
    var tabs = document.querySelectorAll('.vault-warp-tab');
    var panels = document.querySelectorAll('.vault-warp-panel');
    var scheduleNotes = {
        off: 'Vault Warp will not start a backup on a timer. Use Backup now on the Backup/Restore tab when you want a copy.',
        '2h': 'The next run starts 2 hours after the last backup that finished. The hour and minute do not apply. The hourly check can begin later.',
        '4h': 'The next run starts 4 hours after the last backup that finished. The hour and minute do not apply. The hourly check can begin later.',
        '8h': 'The next run starts 8 hours after the last backup that finished. The hour and minute do not apply. The hourly check can begin later.',
        '12h': 'The next run starts 12 hours after the last backup that finished. The hour and minute do not apply.',
        daily: 'A run starts at this time each day. The hourly check can begin later in that hour.',
        weekly: 'A run starts at this time once six days have passed since the last backup.',
        fortnightly: 'A run starts at this time once 14 days have passed since the last backup.',
        monthly: 'A run starts at this time once during each calendar month.'
    };

    function cookieFlags() {
        var path = window.vaultWarpAdmin && vaultWarpAdmin.cookiePath ? vaultWarpAdmin.cookiePath : '/';
        var secure = window.vaultWarpAdmin && vaultWarpAdmin.secureCookie ? '; secure' : '';
        return '; path=' + path + '; max-age=2592000; samesite=lax' + secure;
    }

    function rememberTab(id) {
        document.cookie = 'vault_warp_tab=' + encodeURIComponent(id) + cookieFlags();
    }

    function showTab(id) {
        var found = false;
        Array.prototype.forEach.call(panels, function (panel) {
            var on = panel.getAttribute('data-vault-warp-panel') === id;
            panel.classList.toggle('is-active', on);
            if (on) {
                found = true;
            }
        });
        if (!found) {
            return;
        }
        Array.prototype.forEach.call(tabs, function (tab) {
            var on = tab.getAttribute('data-vault-warp-tab') === id;
            tab.classList.toggle('is-active', on);
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        rememberTab(id);
    }

    Array.prototype.forEach.call(tabs, function (tab) {
        tab.addEventListener('click', function () {
            showTab(tab.getAttribute('data-vault-warp-tab'));
        });
    });

    function showCopyRole(id) {
        Array.prototype.forEach.call(document.querySelectorAll('.vault-warp-role-panel'), function (panel) {
            panel.classList.toggle('is-active', panel.getAttribute('data-vault-warp-role-panel') === id);
        });
        Array.prototype.forEach.call(document.querySelectorAll('.vault-warp-role'), function (button) {
            var on = button.getAttribute('data-vault-warp-role') === id;
            button.classList.toggle('is-active', on);
            button.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        document.cookie = 'vault_warp_copy_role=' + encodeURIComponent(id) + cookieFlags();
    }

    Array.prototype.forEach.call(document.querySelectorAll('.vault-warp-role'), function (button) {
        button.addEventListener('click', function () {
            showCopyRole(button.getAttribute('data-vault-warp-role'));
        });
    });

    Array.prototype.forEach.call(document.querySelectorAll('.vault-warp-copy-url'), function (button) {
        button.addEventListener('click', function () {
            var value = button.getAttribute('data-copy') || '';
            var label = button.getAttribute('data-label') || 'Copy';
            function markCopied() {
                button.classList.add('is-copied');
                button.lastChild.textContent = ' Copied';
                window.setTimeout(function () {
                    button.classList.remove('is-copied');
                    button.lastChild.textContent = ' ' + label;
                }, 1600);
            }
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(value).then(markCopied).catch(function () {
                    window.prompt('Copy this', value);
                });
                return;
            }
            window.prompt('Copy this', value);
        });
    });

    function explainSchedule() {
        var select = document.getElementById('vault-warp-schedule');
        var clock = document.getElementById('vault-warp-clock');
        var note = document.getElementById('vault-warp-schedule-note');
        if (!select) {
            return;
        }
        var value = select.value;
        var timed = value === 'daily' || value === 'weekly' || value === 'fortnightly' || value === 'monthly';
        if (clock) {
            clock.hidden = !timed;
        }
        if (note && scheduleNotes[value]) {
            note.textContent = scheduleNotes[value];
        }
    }

    var schedule = document.getElementById('vault-warp-schedule');
    if (schedule) {
        schedule.addEventListener('change', explainSchedule);
        explainSchedule();
    }

    var retentionPreset = document.getElementById('vault-warp-retention-preset');
    var retentionTiers = ['daily', 'weekly', 'monthly', 'yearly'];

    function retentionInputs(prefix) {
        return retentionTiers.map(function (tier) {
            return document.querySelector('input[name="' + prefix + '_' + tier + '"]');
        });
    }

    function retentionSignature(prefix) {
        return retentionInputs(prefix).map(function (input) {
            return input ? String(parseInt(input.value, 10) || 0) : '';
        }).join(',');
    }

    function matchRetentionPreset() {
        if (!retentionPreset) {
            return;
        }
        var local = retentionSignature('retention');
        var remote = retentionSignature('remote_retention');
        var matched = '';
        Array.prototype.forEach.call(retentionPreset.options, function (option) {
            if (option.getAttribute('data-local') === local && option.getAttribute('data-remote') === remote) {
                matched = option.value;
            }
        });
        retentionPreset.value = matched;
    }

    function applyRetentionPreset() {
        if (!retentionPreset) {
            return;
        }
        var option = retentionPreset.options[retentionPreset.selectedIndex];
        if (!option || !option.getAttribute('data-local')) {
            return;
        }
        var local = option.getAttribute('data-local').split(',');
        var remote = option.getAttribute('data-remote').split(',');
        retentionInputs('retention').forEach(function (input, index) {
            if (input) {
                input.value = local[index];
            }
        });
        retentionInputs('remote_retention').forEach(function (input, index) {
            if (input) {
                input.value = remote[index];
            }
        });
    }

    if (retentionPreset) {
        retentionPreset.addEventListener('change', applyRetentionPreset);
        ['retention', 'remote_retention'].forEach(function (prefix) {
            retentionInputs(prefix).forEach(function (input) {
                if (input) {
                    input.addEventListener('input', matchRetentionPreset);
                }
            });
        });
        matchRetentionPreset();
    }

    function syncRemote() {
        Array.prototype.forEach.call(document.querySelectorAll('.vault-warp-remote-toggle'), function (box) {
            var panel = document.querySelector('.vault-warp-remote-panel[data-remote="' + box.value + '"]');
            if (panel) {
                panel.classList.toggle('is-open', box.checked);
            }
        });
    }

    Array.prototype.forEach.call(document.querySelectorAll('.vault-warp-remote-toggle'), function (box) {
        box.addEventListener('change', syncRemote);
    });
    syncRemote();

    var sftpBox = document.getElementById('vault-warp-use-sftp');
    var ftpPort = document.getElementById('vault-warp-ftp-port');
    function syncSftp() {
        if (!sftpBox) {
            return;
        }
        var on = sftpBox.checked;
        var ftpWarn = document.getElementById('vault-warp-ftp-warn');
        var sftpWarn = document.getElementById('vault-warp-sftp-warn');
        var ftpExt = document.getElementById('vault-warp-ftp-ext');
        if (ftpWarn) {
            ftpWarn.hidden = on;
        }
        if (sftpWarn) {
            sftpWarn.hidden = !on;
        }
        if (ftpExt) {
            ftpExt.hidden = on;
        }
    }
    if (sftpBox) {
        sftpBox.addEventListener('change', function () {
            if (ftpPort) {
                if (sftpBox.checked && (ftpPort.value === '' || ftpPort.value === '21')) {
                    ftpPort.value = '22';
                } else if (!sftpBox.checked && ftpPort.value === '22') {
                    ftpPort.value = '21';
                }
            }
            syncSftp();
        });
        syncSftp();
    }

    function appendStorageFields(body, storage) {
        Array.prototype.forEach.call(storage.querySelectorAll('input, select, textarea'), function (field) {
            if (!field.name || field.type === 'button' || field.type === 'submit') {
                return;
            }
            if (field.type === 'radio') {
                if (field.checked) {
                    body.append(field.name, field.value);
                }
                return;
            }
            if (field.type === 'checkbox') {
                body.append(field.name, field.checked ? '1' : '0');
                return;
            }
            if (field.type === 'password' && field.value === '') {
                return;
            }
            body.append(field.name, field.value);
        });
    }

    Array.prototype.forEach.call(document.querySelectorAll('.vault-warp-test'), function (button) {
        button.addEventListener('click', function () {
            var storage = document.querySelector('[data-vault-warp-panel="storage"]');
            var panel = button.closest('.vault-warp-remote-panel');
            var result = panel ? panel.querySelector('.vault-warp-test-result') : null;
            var status = document.getElementById('vault-warp-storage-status');
            var body = new FormData();
            body.append('action', 'vault_warp_test');
            body.append('probe', button.getAttribute('data-probe') || 'connect');
            body.append('test_target', button.getAttribute('data-remote') || '');
            body.append('_ajax_nonce', window.vaultWarpAdmin ? vaultWarpAdmin.testNonce : '');
            if (storage) {
                appendStorageFields(body, storage);
            }
            if (result) {
                result.hidden = false;
                result.className = 'vault-warp-test-result';
                result.textContent = 'Testing…';
            }
            if (status) {
                status.hidden = true;
                status.textContent = '';
            }
            button.disabled = true;
            fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
                .then(function (response) { return response.json(); })
                .then(function (payload) {
                    var message = payload && payload.data && payload.data.message ? payload.data.message : 'The test finished.';
                    var ok = payload && payload.success;
                    if (result) {
                        result.textContent = message;
                        if (ok && payload.data && payload.data.warning) {
                            result.classList.add('is-warn');
                        } else {
                            result.classList.add(ok ? 'is-ok' : 'is-bad');
                        }
                    }
                    var retentionNote = document.getElementById('vault-warp-retention-remote-note');
                    if (retentionNote && payload && payload.data && payload.data.retentionNote) {
                        retentionNote.hidden = false;
                        retentionNote.textContent = payload.data.retentionNote;
                    }
                    if (status && ok && payload.data && payload.data.saved) {
                        status.hidden = false;
                        status.textContent = 'Settings saved.';
                    }
                })
                .catch(function () {
                    if (result) {
                        result.textContent = 'The test request did not finish.';
                        result.classList.add('is-bad');
                    }
                })
                .then(function () {
                    button.disabled = false;
                });
        });
    });

    function backupChecks() {
        return document.querySelectorAll('#vault-warp-delete-form .vault-warp-backup-check');
    }

    function setAllBackups(on) {
        Array.prototype.forEach.call(backupChecks(), function (box) {
            box.checked = on;
        });
        var header = document.getElementById('vault-warp-select-backups');
        if (header) {
            header.checked = on && backupChecks().length > 0;
        }
    }

    var selectBackups = document.getElementById('vault-warp-select-backups');
    if (selectBackups) {
        selectBackups.addEventListener('change', function () {
            setAllBackups(selectBackups.checked);
        });
    }
    var selectAll = document.getElementById('vault-warp-select-all');
    if (selectAll) {
        selectAll.addEventListener('click', function () {
            setAllBackups(true);
        });
    }
    var deselect = document.getElementById('vault-warp-deselect');
    if (deselect) {
        deselect.addEventListener('click', function () {
            setAllBackups(false);
        });
    }

    var lastCheck = -1;
    Array.prototype.forEach.call(backupChecks(), function (box, index) {
        box.addEventListener('click', function (event) {
            if (event.shiftKey && lastCheck > -1) {
                var boxes = backupChecks();
                var start = Math.min(lastCheck, index);
                var end = Math.max(lastCheck, index);
                var i;
                for (i = start; i <= end; i++) {
                    boxes[i].checked = box.checked;
                }
            }
            lastCheck = index;
        });
    });

    var logModal = document.getElementById('vault-warp-log-modal');
    var logBody = document.getElementById('vault-warp-log-body');
    var logTitle = document.getElementById('vault-warp-log-title');
    var logDownload = document.getElementById('vault-warp-log-download');
    var logClose = document.getElementById('vault-warp-log-close');
    function closeLog() {
        if (!logModal) {
            return;
        }
        logModal.classList.remove('is-open');
        logModal.hidden = true;
    }
    if (logClose) {
        logClose.addEventListener('click', closeLog);
    }
    if (logModal) {
        logModal.addEventListener('click', function (event) {
            if (event.target === logModal) {
                closeLog();
            }
        });
    }
    Array.prototype.forEach.call(document.querySelectorAll('.vault-warp-view-log'), function (button) {
        button.addEventListener('click', function () {
            if (!logModal || !logBody) {
                return;
            }
            var id = button.getAttribute('data-backup') || '';
            logBody.textContent = 'Loading the log…';
            if (logTitle) {
                logTitle.textContent = button.getAttribute('data-log-name') || 'backup-log.txt';
            }
            if (logDownload) {
                logDownload.setAttribute('data-backup', id);
                logDownload.setAttribute('data-log-nonce', button.getAttribute('data-log-nonce') || '');
            }
            logModal.hidden = false;
            logModal.classList.add('is-open');
            var body = new FormData();
            body.append('action', 'vault_warp_backup_log');
            body.append('backup_id', id);
            body.append('_ajax_nonce', window.vaultWarpAdmin ? vaultWarpAdmin.logNonce : '');
            fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
                .then(function (response) { return response.json(); })
                .then(function (payload) {
                    var text = payload && payload.data && payload.data.text ? payload.data.text : 'No log was saved with this backup.';
                    logBody.textContent = text;
                    if (logTitle && payload && payload.data && payload.data.title) {
                        logTitle.textContent = payload.data.title;
                    }
                })
                .catch(function () {
                    logBody.textContent = 'The log could not be loaded.';
                });
        });
    });

    var noteForm = document.getElementById('vault-warp-note-form');
    var noteId = document.getElementById('vault-warp-note-id');
    var noteValue = document.getElementById('vault-warp-note-value');
    function saveNote(row) {
        var input = row ? row.querySelector('.vault-warp-note-input') : null;
        if (!noteForm || !noteId || !noteValue || !row || !input) {
            return;
        }
        noteId.value = row.getAttribute('data-backup') || '';
        noteValue.value = input.value;
        noteForm.submit();
    }
    Array.prototype.forEach.call(document.querySelectorAll('.vault-warp-note-save'), function (button) {
        button.addEventListener('click', function () {
            saveNote(button.closest('tr'));
        });
    });
    Array.prototype.forEach.call(document.querySelectorAll('.vault-warp-note-input'), function (input) {
        input.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter') {
                return;
            }
            event.preventDefault();
            saveNote(input.closest('tr'));
        });
    });

    var sendForm = document.getElementById('vault-warp-send-form');
    var sendId = document.getElementById('vault-warp-send-id');
    function submitSend(id) {
        if (!sendForm || !sendId || !id) {
            return;
        }
        sendId.value = id;
        sendForm.submit();
    }
    Array.prototype.forEach.call(document.querySelectorAll('.vault-warp-send'), function (button) {
        button.addEventListener('click', function () {
            var row = button.closest('tr');
            submitSend(row ? row.getAttribute('data-backup') : '');
        });
    });
    function postFile(action, nonce, fields) {
        var form = document.createElement('form');
        form.method = 'post';
        form.action = window.vaultWarpAdmin && vaultWarpAdmin.adminPost ? vaultWarpAdmin.adminPost : 'admin-post.php';
        function add(name, value) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            form.appendChild(input);
        }
        add('action', action);
        add('_wpnonce', nonce);
        Object.keys(fields).forEach(function (key) {
            add(key, fields[key]);
        });
        document.body.appendChild(form);
        form.submit();
    }
    function downloadRow(row, parts) {
        if (!row || row.getAttribute('data-download') !== '1') {
            window.alert('That backup is not on this server.');
            return;
        }
        postFile('vault_warp_download', row.getAttribute('data-download-nonce') || '', {
            backup_id: row.getAttribute('data-backup') || '',
            parts: parts || 'all'
        });
    }
    Array.prototype.forEach.call(document.querySelectorAll('.vault-warp-part'), function (button) {
        button.addEventListener('click', function () {
            downloadRow(button.closest('tr'), button.getAttribute('data-parts') || 'all');
        });
    });
    Array.prototype.forEach.call(document.querySelectorAll('.vault-warp-download'), function (button) {
        button.addEventListener('click', function () {
            downloadRow(button.closest('tr'), 'all');
        });
    });
    if (logDownload) {
        logDownload.addEventListener('click', function () {
            postFile('vault_warp_log', logDownload.getAttribute('data-log-nonce') || '', {
                backup_id: logDownload.getAttribute('data-backup') || ''
            });
        });
    }
    var downloadSelected = document.getElementById('vault-warp-download-selected');
    if (downloadSelected) {
        downloadSelected.addEventListener('click', function () {
            var checked = document.querySelectorAll('.vault-warp-backup-check:checked');
            if (checked.length !== 1) {
                window.alert('Select one backup to download.');
                return;
            }
            downloadRow(checked[0].closest('tr'), 'all');
        });
    }
    var sendSelected = document.getElementById('vault-warp-send-selected');
    if (sendSelected) {
        sendSelected.addEventListener('click', function () {
            var checked = document.querySelectorAll('.vault-warp-backup-check:checked');
            if (checked.length !== 1) {
                window.alert('Select one backup to copy to remote storage.');
                return;
            }
            submitSend(checked[0].value);
        });
    }

    var restoreForm = document.getElementById('vault-warp-restore-form');
    Array.prototype.forEach.call(document.querySelectorAll('.vault-warp-restore'), function (button) {
        button.addEventListener('click', function () {
            var row = button.closest('tr');
            if (!row || !restoreForm) {
                return;
            }
            var present = (row.getAttribute('data-parts') || '').split(',');
            document.getElementById('vault-warp-restore-id').value = row.getAttribute('data-backup') || '';
            var title = document.getElementById('vault-warp-restore-title');
            if (title) {
                title.textContent = 'Restore ' + (row.getAttribute('data-when') || '');
            }
            Array.prototype.forEach.call(restoreForm.querySelectorAll('input[data-component]'), function (input) {
                var on = present.indexOf(input.getAttribute('data-component')) !== -1;
                input.checked = on;
                input.disabled = !on;
                input.parentNode.hidden = !on;
            });
            var clean = document.getElementById('vault-warp-clean');
            var incremental = row.getAttribute('data-incremental') === '1';
            if (clean) {
                clean.checked = false;
                clean.disabled = incremental;
            }
            var prefixNote = document.getElementById('vault-warp-prefix-note');
            var prefixBox = document.getElementById('vault-warp-prefix');
            if (prefixNote && prefixBox) {
                var sitePrefix = prefixBox.getAttribute('data-site-prefix') || '';
                var backupPrefix = row.getAttribute('data-prefix') || '';
                if (backupPrefix && backupPrefix !== sitePrefix) {
                    prefixNote.textContent = 'This backup uses table prefix ' + backupPrefix + '. This site uses ' + sitePrefix + '.';
                } else if (backupPrefix) {
                    prefixNote.textContent = 'This backup uses the same table prefix as this site (' + sitePrefix + ').';
                } else {
                    prefixNote.textContent = 'This site uses table prefix ' + sitePrefix + '.';
                }
            }
            var siteMode = restoreForm.querySelector('input[name="prefix_mode"][value="site"]');
            if (siteMode) {
                siteMode.checked = true;
            }
            restoreForm.hidden = false;
            loadPlugins(row.getAttribute('data-backup') || '');
            restoreForm.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        });
    });
    var pluginPicker = document.getElementById('vault-warp-plugin-picker');
    var pluginList = document.getElementById('vault-warp-plugin-list');
    var pluginStatus = document.getElementById('vault-warp-plugin-status');
    var pluginsAll = document.getElementById('vault-warp-plugins-all');
    function pluginsBox() {
        return restoreForm ? restoreForm.querySelector('input[data-component="plugins"]') : null;
    }
    function syncPluginPicker() {
        var box = pluginsBox();
        var show = box && box.checked && !box.disabled && !box.parentNode.hidden;
        if (pluginPicker) {
            pluginPicker.hidden = !show;
        }
    }
    function setPluginChecks(allOn) {
        if (!pluginList) {
            return;
        }
        Array.prototype.forEach.call(pluginList.querySelectorAll('input[name="plugin_slugs[]"]'), function (input) {
            if (input.getAttribute('data-leave') === '1') {
                input.checked = false;
                input.disabled = true;
                return;
            }
            input.disabled = allOn;
            input.checked = true;
        });
    }
    if (pluginsAll) {
        pluginsAll.addEventListener('change', function () {
            setPluginChecks(pluginsAll.checked);
        });
    }
    if (restoreForm) {
        restoreForm.addEventListener('change', function (event) {
            if (event.target && event.target.getAttribute('data-component') === 'plugins') {
                syncPluginPicker();
            }
        });
    }
    function loadPlugins(id) {
        syncPluginPicker();
        if (!pluginList || !pluginStatus || !id || typeof vaultWarpAdmin === 'undefined') {
            return;
        }
        pluginList.innerHTML = '';
        pluginStatus.textContent = 'Loading the plugins in this backup.';
        if (pluginsAll) {
            pluginsAll.checked = true;
        }
        var body = new FormData();
        body.append('action', 'vault_warp_plugins');
        body.append('_ajax_nonce', vaultWarpAdmin.pluginNonce || '');
        body.append('backup_id', id);
        fetch(window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (response) { return response.json(); })
            .then(function (payload) {
                if (!payload || !payload.success || !payload.data) {
                    pluginStatus.textContent = 'The plugin list could not be read.';
                    return;
                }
                var plugins = payload.data.plugins || [];
                var current = payload.data.current || '';
                if (!plugins.length) {
                    pluginStatus.textContent = 'This backup has no plugins.';
                    return;
                }
                pluginStatus.textContent = plugins.length + (plugins.length === 1 ? ' plugin is in this backup.' : ' plugins are in this backup.');
                plugins.forEach(function (plugin) {
                    var label = document.createElement('label');
                    var input = document.createElement('input');
                    input.type = 'checkbox';
                    input.name = 'plugin_slugs[]';
                    input.value = plugin.slug;
                    input.checked = !plugin.leave;
                    input.disabled = true;
                    if (plugin.leave) {
                        input.setAttribute('data-leave', '1');
                        input.checked = false;
                    }
                    label.appendChild(input);
                    var text = ' ' + (plugin.name || plugin.slug);
                    if (plugin.version) {
                        text += ' ' + plugin.version;
                    }
                    if (plugin.leave) {
                        text += current
                            ? ' — this site is running Vault Warp ' + current + ', so this older copy stays out'
                            : ' — this copy stays out';
                    }
                    label.appendChild(document.createTextNode(text));
                    pluginList.appendChild(label);
                });
                if (pluginsAll) {
                    setPluginChecks(pluginsAll.checked);
                }
            })
            .catch(function () {
                pluginStatus.textContent = 'The plugin list could not be read.';
            });
    }
    if (restoreForm) {
        restoreForm.addEventListener('submit', function (event) {
            if (restoreForm.getAttribute('data-started') === '1') {
                event.preventDefault();
                return;
            }
            var chosen = restoreForm.querySelectorAll('input[data-component]:checked');
            if (!chosen.length) {
                return;
            }
            var proceedBox = restoreForm.querySelector('input[name="confirm_proceed"]');
            if (!proceedBox || proceedBox.value !== 'PROCEED') {
                event.preventDefault();
                window.alert('Type PROCEED in the box. The restore was not started.');
                if (proceedBox) {
                    proceedBox.focus();
                }
                return;
            }
            var prefixMode = restoreForm.querySelector('input[name="prefix_mode"]:checked');
            var prefixInput = restoreForm.querySelector('input[name="table_prefix"]');
            if (prefixMode && prefixMode.value === 'new') {
                var typed = prefixInput ? prefixInput.value.replace(/\s+/g, '') : '';
                if (!/^[A-Za-z][A-Za-z0-9_]{0,30}_$/.test(typed)) {
                    event.preventDefault();
                    window.alert('A new table prefix must start with a letter, end with an underscore, and use only letters, numbers, and underscores.');
                    return;
                }
            }
            var plugins = pluginsBox();
            if (plugins && plugins.checked && pluginsAll && !pluginsAll.checked) {
                var picked = pluginList ? pluginList.querySelectorAll('input[name="plugin_slugs[]"]:checked') : [];
                if (!picked.length) {
                    event.preventDefault();
                    window.alert('Choose at least one plugin, or tick All plugins in this backup.');
                    return;
                }
            }
            restoreForm.setAttribute('data-started', '1');
            var submit = restoreForm.querySelector('[type="submit"]');
            if (submit) {
                submit.value = 'Starting restore…';
                window.setTimeout(function () {
                    submit.disabled = true;
                }, 0);
            }
            var wrap = document.querySelector('.vault-warp-wrap');
            if (!wrap) {
                return;
            }
            var modal = document.createElement('div');
            modal.className = 'vault-warp-modal';
            modal.id = 'vault-warp-modal';
            var card = document.createElement('div');
            card.className = 'vault-warp-modal-panel vault-warp-card vault-warp-running';
            card.setAttribute('role', 'dialog');
            card.setAttribute('aria-modal', 'true');
            var heading = document.createElement('h2');
            heading.id = 'vault-warp-phase';
            heading.textContent = 'Restore is still running';
            card.appendChild(heading);
            var note = document.createElement('p');
            note.className = 'vault-warp-warn';
            note.textContent = 'This window stays up until the restore finishes. Do not close this tab before then.';
            card.appendChild(note);
            var steps = document.createElement('ol');
            steps.className = 'vault-warp-job-steps';
            ['Open the backup', 'Check the files', 'Decrypt the database', 'Restore each part', 'Update the site address', 'Finish'].forEach(function (label, index) {
                var item = document.createElement('li');
                item.className = index === 0 ? 'is-active' : 'is-wait';
                item.textContent = label;
                steps.appendChild(item);
            });
            card.appendChild(steps);
            var bars = document.createElement('div');
            bars.className = 'vault-warp-bars';
            Array.prototype.forEach.call(restoreForm.querySelectorAll('input[data-component]'), function (input) {
                if (input.parentNode && input.parentNode.hidden) {
                    return;
                }
                var row = document.createElement('div');
                var selected = input.checked && !input.disabled;
                row.className = 'vault-warp-bar is-' + (selected ? 'wait' : 'skip');
                var label = document.createElement('span');
                label.className = 'vault-warp-bar-label';
                label.textContent = (input.parentNode.textContent || '').replace(/^\s+|\s+$/g, '');
                var status = document.createElement('span');
                status.className = 'vault-warp-bar-note';
                status.textContent = selected ? 'Waiting' : 'Not selected';
                var track = document.createElement('span');
                track.className = 'vault-warp-bar-track';
                var fill = document.createElement('span');
                fill.style.width = '0%';
                track.appendChild(fill);
                row.appendChild(label);
                row.appendChild(status);
                row.appendChild(track);
                bars.appendChild(row);
            });
            card.appendChild(bars);
            modal.appendChild(card);
            document.body.appendChild(modal);
        });
    }
    var restoreCancel = document.getElementById('vault-warp-restore-cancel');
    if (restoreCancel && restoreForm) {
        restoreCancel.addEventListener('click', function () {
            restoreForm.hidden = true;
        });
    }

    var deleteForm = document.getElementById('vault-warp-delete-form');
    function confirmDelete(count) {
        if (!count) {
            window.alert('Select at least one backup to delete.');
            return false;
        }
        var prompt = count === 1
            ? 'Delete this backup? This cannot be undone.'
            : 'Delete these ' + count + ' backups? This cannot be undone.';
        return window.confirm(prompt);
    }
    if (deleteForm) {
        deleteForm.addEventListener('submit', function (event) {
            var chosen = deleteForm.querySelectorAll('.vault-warp-backup-check:checked');
            if (!confirmDelete(chosen.length)) {
                event.preventDefault();
            }
        });
    }
    Array.prototype.forEach.call(document.querySelectorAll('.vault-warp-row-delete'), function (button) {
        button.addEventListener('click', function () {
            var row = button.closest('tr');
            var box = row ? row.querySelector('.vault-warp-backup-check') : null;
            if (!box || !confirmDelete(1)) {
                return;
            }
            Array.prototype.forEach.call(backupChecks(), function (other) {
                other.checked = other === box;
            });
            if (deleteForm) {
                deleteForm.submit();
            }
        });
    });

    var chooseZip = document.getElementById('vault-warp-choose-zip');
    var bundle = document.getElementById('vault-warp-bundle');
    if (chooseZip && bundle) {
        chooseZip.addEventListener('click', function () {
            bundle.click();
        });
        bundle.addEventListener('change', function () {
            var name = document.getElementById('vault-warp-zip-name');
            if (name) {
                name.textContent = bundle.files && bundle.files.length ? bundle.files[0].name : 'No file chosen';
            }
        });
    }

    function jobPhase() {
        return window.vaultWarpAdmin && vaultWarpAdmin.phase ? String(vaultWarpAdmin.phase) : '';
    }
    function jobIsActive() {
        var phase = jobPhase();
        return phase !== '' && phase !== 'error' && phase !== 'done';
    }
    function jobWritesFiles() {
        var type = window.vaultWarpAdmin && vaultWarpAdmin.jobType ? String(vaultWarpAdmin.jobType) : '';
        return type === 'pull' || type === 'restore';
    }
    function onLeave(event) {
        event.preventDefault();
        event.returnValue = 'A restore is still running. Leaving can leave this site only partly restored.';
    }
    function setLeaveWarning(on) {
        window.removeEventListener('beforeunload', onLeave);
        if (on) {
            window.addEventListener('beforeunload', onLeave);
        }
    }
    function hideAuthCheck() {
        var authWrap = document.getElementById('wp-auth-check-wrap');
        if (authWrap) {
            authWrap.classList.add('hidden');
            authWrap.style.display = 'none';
        }
        if (window.jQuery) {
            window.jQuery(document).off('heartbeat-tick.wp-auth-check');
        }
    }
    if (jobIsActive() && jobWritesFiles()) {
        setLeaveWarning(true);
        hideAuthCheck();
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', hideAuthCheck);
        } else {
            window.setTimeout(hideAuthCheck, 0);
        }
    }
    var statusDone = false;
    function finishedHeading(serverTitle) {
        if (serverTitle) {
            return serverTitle;
        }
        var type = window.vaultWarpAdmin && vaultWarpAdmin.jobType ? String(vaultWarpAdmin.jobType) : '';
        if (type === 'restore') {
            return 'Restore complete';
        }
        if (type === 'pull') {
            return 'Site copy complete';
        }
        if (type === 'send') {
            return 'Remote copy complete';
        }
        if (type === 'backup') {
            return 'Backup complete';
        }
        return 'Finished';
    }
    function closeStatus() {
        statusDone = false;
        setLeaveWarning(false);
        if (!window.vaultWarpAdmin || !vaultWarpAdmin.statusNonce || !vaultWarpAdmin.statusAction) {
            var modal = document.getElementById('vault-warp-modal');
            if (modal && modal.parentNode) {
                modal.parentNode.removeChild(modal);
            }
            return;
        }
        var form = document.createElement('form');
        form.method = 'post';
        form.action = vaultWarpAdmin.statusAction;
        var action = document.createElement('input');
        action.type = 'hidden';
        action.name = 'action';
        action.value = 'vault_warp_dismiss_status';
        var nonce = document.createElement('input');
        nonce.type = 'hidden';
        nonce.name = '_wpnonce';
        nonce.value = vaultWarpAdmin.statusNonce;
        form.appendChild(action);
        form.appendChild(nonce);
        document.body.appendChild(form);
        form.submit();
    }
    function armDismiss() {
        var modal = document.getElementById('vault-warp-modal');
        if (modal && modal.parentNode !== document.body) {
            document.body.appendChild(modal);
        }
        window.addEventListener('click', function (event) {
            if (!statusDone) {
                return;
            }
            var target = event.target;
            var panel = document.querySelector('.vault-warp-modal-panel');
            var closer = target && target.closest && target.closest('.vault-warp-close');
            if (panel && target && panel.contains(target) && !closer) {
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            closeStatus();
        }, true);
        if (modal) {
            modal.addEventListener('click', function (event) {
                if (!statusDone) {
                    return;
                }
                var panel = modal.querySelector('.vault-warp-modal-panel');
                var closer = event.target && event.target.closest && event.target.closest('.vault-warp-close');
                if (panel && panel.contains(event.target) && !closer) {
                    return;
                }
                event.preventDefault();
                closeStatus();
            });
        }
    }
    function closeButton() {
        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'button button-primary vault-warp-close';
        close.textContent = 'Close';
        return close;
    }
    function showComplete(serverTitle, serverMessage) {
        setLeaveWarning(false);
        var copying = jobWritesFiles();
        var title = document.getElementById('vault-warp-phase');
        if (title) {
            title.textContent = finishedHeading(serverTitle);
            title.className = 'vault-warp-complete';
        }
        var panel = document.querySelector('.vault-warp-modal-panel');
        if (panel) {
            panel.classList.add('is-complete');
            panel.classList.remove('vault-warp-running');
            Array.prototype.forEach.call(panel.querySelectorAll('.vault-warp-job-steps li'), function (item) {
                item.className = 'is-done';
            });
            Array.prototype.forEach.call(panel.querySelectorAll('.vault-warp-bar'), function (row) {
                if (row.classList.contains('is-skip')) {
                    return;
                }
                row.classList.remove('is-wait', 'is-active', 'is-error');
                row.classList.add('is-done');
                var note = row.querySelector('.vault-warp-bar-note');
                if (note && note.textContent !== 'Not selected') {
                    note.textContent = 'Done';
                }
                var fill = row.querySelector('.vault-warp-bar-track > span');
                if (fill) {
                    fill.style.width = '100%';
                }
            });
            var warn = panel.querySelector('.vault-warp-warn');
            if (warn) {
                warn.hidden = true;
            }
            var watch = panel.querySelector('form');
            if (watch) {
                watch.hidden = true;
            }
            if (copying && window.vaultWarpAdmin && vaultWarpAdmin.loginUrl && !panel.querySelector('.vault-warp-login')) {
                var note = document.createElement('p');
                note.textContent = serverMessage || 'The site copy finished. Log in to the admin panel.';
                var login = document.createElement('p');
                var link = document.createElement('a');
                link.className = 'button button-primary vault-warp-login';
                link.href = vaultWarpAdmin.loginUrl;
                link.textContent = 'Log in';
                login.appendChild(link);
                panel.appendChild(note);
                panel.appendChild(login);
            } else if (!panel.querySelector('.vault-warp-close')) {
                panel.insertBefore(closeButton(), panel.firstChild);
                panel.appendChild(closeButton());
            }
        }
        statusDone = !copying;
        if (!copying) {
            armDismiss();
        }
    }
    function showStopped(message) {
        setLeaveWarning(false);
        var card = document.querySelector('.vault-warp-modal-panel');
        if (!card) {
            return;
        }
        card.classList.remove('vault-warp-running');
        card.classList.add('vault-warp-warn');
        card.textContent = '';
        var line = document.createElement('p');
        var strong = document.createElement('strong');
        strong.textContent = 'Stopped. ';
        line.appendChild(strong);
        line.appendChild(document.createTextNode(message || 'The last job stopped.'));
        card.appendChild(closeButton());
        card.appendChild(line);
        card.appendChild(closeButton());
        statusDone = true;
        armDismiss();
    }

    var box = document.getElementById('vault-warp-live');
    function paintProgress(progress) {
        if (!progress) {
            return;
        }
        var title = document.getElementById('vault-warp-phase');
        if (title && progress.title) {
            title.textContent = progress.title;
        }
        var steps = document.getElementById('vault-warp-steps');
        if (steps && progress.steps) {
            steps.innerHTML = '';
            progress.steps.forEach(function (step) {
                var item = document.createElement('li');
                item.className = 'is-' + (step.state || 'wait');
                item.textContent = step.label;
                steps.appendChild(item);
            });
        }
        var bars = document.getElementById('vault-warp-bars');
        if (bars && progress.bars) {
            bars.innerHTML = '';
            progress.bars.forEach(function (bar) {
                var row = document.createElement('div');
                row.className = 'vault-warp-bar is-' + (bar.state || 'wait');
                var label = document.createElement('span');
                label.className = 'vault-warp-bar-label';
                label.textContent = bar.label;
                var note = document.createElement('span');
                note.className = 'vault-warp-bar-note';
                note.textContent = bar.note || '';
                var track = document.createElement('span');
                track.className = 'vault-warp-bar-track';
                var fill = document.createElement('span');
                fill.style.width = (parseInt(bar.percent, 10) || 0) + '%';
                track.appendChild(fill);
                row.appendChild(label);
                row.appendChild(note);
                row.appendChild(track);
                bars.appendChild(row);
            });
        }
    }
    var pollMisses = 0;
    function reloadFinished(always) {
        setLeaveWarning(false);
        if (!always && window.sessionStorage && sessionStorage.getItem('vaultWarpReloaded') === '1') {
            showStopped('This screen is out of date. Reload the page.');
            return;
        }
        if (window.sessionStorage) {
            sessionStorage.setItem('vaultWarpReloaded', '1');
        }
        var url = window.vaultWarpAdmin && vaultWarpAdmin.doneUrl ? vaultWarpAdmin.doneUrl : window.location.href;
        window.location.replace(url + '&fresh=' + Date.now());
    }
    function applyPoll(payload) {
        if (!payload || payload.success === false || !payload.data) {
            window.setTimeout(pollOpen, 1500);
            return;
        }
        pollMisses = 0;
        if (window.sessionStorage) {
            sessionStorage.removeItem('vaultWarpReloaded');
        }
        if (box && typeof payload.data.log === 'string') {
            box.textContent = payload.data.log;
        }
        if (payload.data.failed) {
            showStopped(payload.data.message);
            return;
        }
        if (payload.data.done) {
            if (jobWritesFiles()) {
                showComplete(payload.data.completeTitle || '', payload.data.completeMessage || '');
                return;
            }
            if (payload.data.reload) {
                reloadFinished(true);
                return;
            }
            showComplete(payload.data.completeTitle || '', payload.data.completeMessage || '');
            return;
        }
        paintProgress(payload.data.progress);
        window.setTimeout(poll, 1500);
    }
    function poll() {
        var body = new FormData();
        body.append('action', 'vault_warp_nudge');
        body.append('_ajax_nonce', vaultWarpAdmin.nonce);
        fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (response) {
                if (response.status === 403 || response.status === 401) {
                    throw new Error('auth');
                }
                if (!response.ok) {
                    throw new Error('status');
                }
                return response.json();
            })
            .then(applyPoll)
            .catch(function () {
                window.setTimeout(pollOpen, 1500);
            });
    }
    function pollOpen() {
        if (!window.vaultWarpAdmin || !vaultWarpAdmin.chainToken) {
            window.setTimeout(poll, 2000);
            return;
        }
        var body = new FormData();
        body.append('action', 'vault_warp_nudge_open');
        body.append('token', vaultWarpAdmin.chainToken);
        fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (response) {
                if (response.status === 403 && jobWritesFiles()) {
                    showComplete('Site copy complete', 'The site copy finished. Log in to the admin panel.');
                    return null;
                }
                if (!response.ok) {
                    throw new Error('status');
                }
                return response.json();
            })
            .then(function (payload) {
                if (payload) {
                    applyPoll(payload);
                }
            })
            .catch(function () {
                window.setTimeout(pollOpen, 2000);
            });
    }
    window.addEventListener('pageshow', function (event) {
        if (event.persisted && document.getElementById('vault-warp-modal')) {
            setLeaveWarning(false);
            window.location.reload();
        }
    });
    if (jobIsActive()) {
        poll();
    }

    var backupOpen = document.getElementById('vault-warp-backup-open');
    var backupMenu = document.getElementById('vault-warp-backup-menu');
    var backupForm = document.getElementById('vault-warp-backup-form');
    function setBackupMenu(open) {
        if (!backupMenu || !backupOpen) {
            return;
        }
        backupMenu.hidden = !open;
        backupOpen.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    if (backupOpen) {
        backupOpen.addEventListener('click', function () {
            setBackupMenu(backupMenu.hidden);
        });
    }
    var backupCancel = document.getElementById('vault-warp-backup-cancel');
    if (backupCancel) {
        backupCancel.addEventListener('click', function () {
            setBackupMenu(false);
        });
    }
    document.addEventListener('click', function (event) {
        if (!backupMenu || backupMenu.hidden || !backupForm) {
            return;
        }
        if (!backupForm.contains(event.target)) {
            setBackupMenu(false);
        }
    });
    if (backupForm) {
        backupForm.addEventListener('submit', function (event) {
            var picked = backupForm.querySelectorAll('input[name="components[]"]:checked');
            if (!picked.length) {
                event.preventDefault();
                window.alert('Choose the database or at least one group of files.');
            }
        });
    }
    var setup = document.getElementById('vault-warp-setup');
    if (setup) {
        var setupSteps = setup.querySelectorAll('[data-setup-step]');
        var setupIndex = 0;
        var setupCount = document.getElementById('vault-warp-setup-count');
        var setupBack = document.getElementById('vault-warp-setup-back');
        var setupNext = document.getElementById('vault-warp-setup-next');
        var setupSave = document.getElementById('vault-warp-setup-save');
        function showSetup() {
            Array.prototype.forEach.call(setupSteps, function (step, index) {
                step.hidden = index !== setupIndex;
            });
            if (setupCount) {
                setupCount.textContent = 'Step ' + (setupIndex + 1) + ' of ' + setupSteps.length;
            }
            if (setupBack) {
                setupBack.hidden = setupIndex === 0;
            }
            if (setupNext) {
                setupNext.hidden = setupIndex === setupSteps.length - 1;
            }
            if (setupSave) {
                setupSave.hidden = setupIndex !== setupSteps.length - 1;
            }
        }
        if (setupNext) {
            setupNext.addEventListener('click', function () {
                if (setupIndex < setupSteps.length - 1) {
                    setupIndex += 1;
                    showSetup();
                }
            });
        }
        if (setupBack) {
            setupBack.addEventListener('click', function () {
                if (setupIndex > 0) {
                    setupIndex -= 1;
                    showSetup();
                }
            });
        }
        showSetup();
    }
    function shareSource(raw) {
        var token = (raw || '').replace(/\s+/g, '');
        if (token.indexOf('hf1.') !== 0) {
            return '';
        }
        var encoded = token.slice(4).replace(/-/g, '+').replace(/_/g, '/');
        while (encoded.length % 4) {
            encoded += '=';
        }
        try {
            var data = JSON.parse(atob(encoded));
            if (data && typeof data.u === 'string' && /^https:\/\//i.test(data.u)) {
                return data.u;
            }
        } catch (err) {
            return '';
        }
        return '';
    }
    var pullForm = document.getElementById('vault-warp-pull-form');
    if (pullForm) {
        var pullKey = pullForm.querySelector('textarea[name="pull_key"]');
        var pullSource = document.getElementById('vault-warp-copy-source');
        function showPullSource() {
            if (!pullSource) {
                return;
            }
            var source = pullKey ? shareSource(pullKey.value) : '';
            pullSource.textContent = source || 'Paste the key. The source address appears here.';
        }
        if (pullKey) {
            pullKey.addEventListener('input', showPullSource);
        }
        pullForm.addEventListener('submit', function (event) {
            showPullSource();
            var box = pullForm.querySelector('input[name="confirm_proceed"]');
            if (!box || box.value !== 'PROCEED') {
                event.preventDefault();
                window.alert('Type PROCEED in the box. The copy was not started.');
                if (box) {
                    box.focus();
                }
            }
        });
    }
    function passphraseDownloadName(site) {
        var host = 'site';
        try {
            host = new URL(site).hostname;
        } catch (err) {
            host = 'site';
        }
        host = host.replace(/[^A-Za-z0-9.-]/g, '') || 'site';
        var day = new Date().toISOString().slice(0, 10);
        return 'Vault-Warp-encryption-passphrase-' + host + '-' + day + '.txt';
    }
    function downloadPassphrase(site, phrase) {
        var name = passphraseDownloadName(site);
        var body = [
            'Vault Warp encryption passphrase',
            'Site: ' + site,
            'Saved: ' + new Date().toISOString().slice(0, 10),
            '',
            'This download is offered once, when the passphrase is saved.',
            'Keep this file off the server.',
            'Vault Warp cannot restore an encrypted database if this passphrase is lost.',
            '',
            'Passphrase:',
            phrase,
            ''
        ].join('\n');
        var blob = new Blob([body], { type: 'text/plain;charset=utf-8' });
        var url = URL.createObjectURL(blob);
        var link = document.createElement('a');
        link.href = url;
        link.download = name;
        document.body.appendChild(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(url);
        return name;
    }
    function offerPassphraseDownload(form, phrase) {
        if (form.getAttribute('data-pass-downloaded') === '1') {
            return true;
        }
        var wrap = document.querySelector('.vault-warp-wrap');
        var site = wrap ? (wrap.getAttribute('data-home-url') || '') : '';
        var modal = document.createElement('div');
        modal.className = 'vault-warp-modal';
        var card = document.createElement('div');
        card.className = 'vault-warp-modal-panel vault-warp-card vault-warp-danger';
        card.setAttribute('role', 'dialog');
        card.setAttribute('aria-modal', 'true');
        var heading = document.createElement('h2');
        heading.textContent = 'Download the encryption passphrase';
        var lead = document.createElement('p');
        lead.appendChild(document.createElement('strong')).textContent = 'This download is offered once.';
        var keep = document.createElement('p');
        keep.textContent = 'The file is for keeping off the server. Its name starts with Vault-Warp-encryption-passphrase. Vault Warp cannot restore an encrypted database if this passphrase is lost.';
        var actions = document.createElement('p');
        var download = document.createElement('button');
        download.type = 'button';
        download.className = 'button button-primary';
        download.textContent = 'Download the passphrase file';
        var cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'button';
        cancel.textContent = 'Cancel';
        cancel.style.marginLeft = '8px';
        actions.appendChild(download);
        actions.appendChild(cancel);
        card.appendChild(heading);
        card.appendChild(lead);
        card.appendChild(keep);
        card.appendChild(actions);
        modal.appendChild(card);
        document.body.appendChild(modal);
        cancel.addEventListener('click', function () {
            modal.remove();
        });
        download.addEventListener('click', function () {
            var filename = downloadPassphrase(site, phrase);
            var hidden = form.querySelector('input[name="passphrase_downloaded"]');
            if (!hidden) {
                hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'passphrase_downloaded';
                form.appendChild(hidden);
            }
            hidden.value = '1';
            form.setAttribute('data-pass-downloaded', '1');
            keep.textContent = 'Saved ' + filename + '. The passphrase is in that file. Keep it off the server. Saving the settings now.';
            download.disabled = true;
            window.setTimeout(function () {
                modal.remove();
                form.submit();
            }, 400);
        });
        return false;
    }
    var settingsForm = document.getElementById('vault-warp-settings-form');
    if (settingsForm) {
        settingsForm.addEventListener('submit', function (event) {
            var field = document.getElementById('vault-warp-passphrase');
            var clear = settingsForm.querySelector('input[name="clear_passphrase"]');
            if (!field || (clear && clear.checked)) {
                return;
            }
            var phrase = field.value;
            var mask = field.getAttribute('data-mask') || '';
            if (phrase === '' || phrase === mask) {
                return;
            }
            if (settingsForm.getAttribute('data-pass-downloaded') === '1') {
                return;
            }
            event.preventDefault();
            offerPassphraseDownload(settingsForm, phrase);
        });
    }
    var setupForm = document.querySelector('form input[name="action"][value="vault_warp_setup"]');
    if (setupForm) {
        setupForm = setupForm.form;
        setupForm.addEventListener('submit', function (event) {
            if (event.submitter && event.submitter.name === 'setup_skip') {
                return;
            }
            var choice = setupForm.querySelector('input[name="setup_pass"]:checked');
            var field = setupForm.querySelector('input[name="setup_passphrase"]');
            if (!choice || choice.value !== 'new' || !field || field.value === '') {
                return;
            }
            if (setupForm.getAttribute('data-pass-downloaded') === '1') {
                return;
            }
            event.preventDefault();
            offerPassphraseDownload(setupForm, field.value);
        });
    }
    var copyKey = document.getElementById('vault-warp-copy-key');
    var keyField = document.getElementById('vault-warp-connection-key');
    if (copyKey && keyField) {
        copyKey.addEventListener('click', function () {
            var value = keyField.value;
            var done = function () {
                copyKey.setAttribute('aria-label', 'Copied');
                var icon = copyKey.querySelector('.dashicons');
                if (icon) {
                    icon.className = 'dashicons dashicons-yes';
                }
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(value).then(done);
                return;
            }
            keyField.focus();
            keyField.select();
            document.execCommand('copy');
            done();
        });
    }
    var serverOpen = document.getElementById('vault-warp-server-open');
    var serverPanel = document.getElementById('vault-warp-server');
    if (serverOpen && serverPanel) {
        serverOpen.addEventListener('click', function () {
            var open = serverPanel.hidden;
            serverPanel.hidden = !open;
            serverOpen.setAttribute('aria-expanded', open ? 'true' : 'false');
            serverOpen.textContent = open ? 'Hide server details' : 'Show server details';
        });
    }
}());
