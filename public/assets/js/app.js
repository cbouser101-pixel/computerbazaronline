(function () {
    'use strict';

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') || '' : '';
    }

    function readJsonScript(id) {
        var el = document.getElementById(id);
        if (!el) return null;
        try {
            return JSON.parse(el.textContent || 'null');
        } catch (e) {
            return null;
        }
    }

    // 1. Light-dismiss fallback for <dialog closedby="any"> & audio cleanup on close
    var canClosedBy = typeof HTMLDialogElement !== 'undefined' && ('closedBy' in HTMLDialogElement.prototype);
    var outsideDialog = function (e, dialog) {
        var r = dialog.getBoundingClientRect();
        return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
    };
    var timerHandle = null;
    var pollHandle = null;
    function initDialogs(root) {
        var scope = root || document;
        if (!canClosedBy) {
            scope.querySelectorAll('dialog[closedby="any"]').forEach(function (dialog) {
                if (dialog.dataset.spaClosedBound) return;
                dialog.dataset.spaClosedBound = '1';
                var pressedOutside = false;
                dialog.addEventListener('pointerdown', function (e) {
                    pressedOutside = outsideDialog(e, dialog);
                });
                dialog.addEventListener('pointerup', function (e) {
                    if (pressedOutside && outsideDialog(e, dialog)) dialog.close();
                });
            });
        }
        scope.querySelectorAll('dialog').forEach(function (dialog) {
            if (dialog.dataset.spaCloseBound) return;
            dialog.dataset.spaCloseBound = '1';
            dialog.addEventListener('close', function () {
                dialog.returnValue = '';
                if (dialog.id === 'aiCallDialog') {
                    clearInterval(timerHandle);
                    clearInterval(pollHandle);
                }
                var audio = dialog.querySelector('audio');
                if (audio) {
                    audio.pause();
                    audio.removeAttribute('src');
                }
            });
        });
    }

    // Global declarative modal open/close triggers (CSP-safe: no inline onclick)
    document.addEventListener('click', function (e) {
        var openTrigger = e.target.closest('[data-open-dialog]');
        if (openTrigger) {
            var targetId = openTrigger.getAttribute('data-open-dialog');
            var dlg = targetId ? document.getElementById(targetId) : null;
            if (dlg && typeof dlg.showModal === 'function') {
                dlg.showModal();
            }
            return;
        }
        var closeTrigger = e.target.closest('[data-close-dialog]');
        if (closeTrigger) {
            var parentDialog = closeTrigger.closest('dialog');
            if (parentDialog) parentDialog.close();
            return;
        }
        var dismissAlert = e.target.closest('[data-dismiss-alert]');
        if (dismissAlert) {
            var alertBox = dismissAlert.closest('.alert');
            if (alertBox) alertBox.remove();
        }
    });

    // 2. Mobile Navigation Drawer (scroll-snap + IntersectionObserver)
    var drawer = document.getElementById('mobileDrawer');
    var drawerOpenBtn = document.getElementById('drawer-open');
    var drawerCloseBtn = document.getElementById('drawer-close');
    if (drawer && drawerOpenBtn) {
        var scroller = drawer.querySelector('.Drawer-scroller');
        var sheet = drawer.querySelector('.Drawer-sheet');

        var openDrawer = async function () {
            drawer.showModal();
            if (typeof CSS !== 'undefined' && CSS.supports && !CSS.supports('scroll-initial-target', 'nearest')) {
                scroller.scrollTo({ left: scroller.offsetWidth, behavior: 'instant' });
                await new Promise(function (r) {
                    requestAnimationFrame(function () { requestAnimationFrame(r); });
                });
            }
            scroller.scrollTo({ left: 0, behavior: 'auto' });
        };

        var closeDrawer = function () {
            scroller.scrollTo({ left: scroller.offsetWidth, behavior: 'auto' });
        };

        var threshold = 1 / Math.max(window.innerWidth, 320);
        var observer = new IntersectionObserver(function (entries) {
            var entry = entries[entries.length - 1];
            if (!entry) return;
            if (entry.intersectionRatio < threshold && drawer.open) {
                drawer.close();
                drawerOpenBtn.setAttribute('aria-expanded', 'false');
            } else if (entry.intersectionRatio === 1) {
                drawerOpenBtn.setAttribute('aria-expanded', 'true');
            }
        }, { root: drawer, threshold: [threshold, 1] });
        if (sheet) observer.observe(sheet);

        drawerOpenBtn.addEventListener('click', openDrawer);
        if (drawerCloseBtn) drawerCloseBtn.addEventListener('click', closeDrawer);
        drawer.addEventListener('click', function (ev) {
            if (sheet && !sheet.contains(ev.target)) closeDrawer();
        });
        drawer.addEventListener('cancel', function (ev) {
            if (ev.cancelable) {
                ev.preventDefault();
                closeDrawer();
            }
        });
    }

    // 3. Password unmask toggle & blur-validated forms
    function initFormsAndToggles(root) {
        var scope = root || document;
        scope.querySelectorAll('[data-toggle-password]').forEach(function (btn) {
            if (btn.dataset.spaBound) return;
            btn.dataset.spaBound = '1';
            btn.addEventListener('click', function () {
                var inputId = btn.getAttribute('data-toggle-password');
                var input = inputId ? document.getElementById(inputId) : null;
                if (!input) return;
                var hidden = input.type === 'password';
                input.type = hidden ? 'text' : 'password';
                btn.setAttribute('aria-pressed', hidden ? 'true' : 'false');
                btn.textContent = hidden ? 'Hide' : 'Show';
            });
        });

        scope.querySelectorAll('form[data-validate="true"]').forEach(function (form) {
            if (form.dataset.spaBound) return;
            form.dataset.spaBound = '1';
            var fields = form.querySelectorAll('input, select, textarea');
            fields.forEach(function (field) {
                field.addEventListener('blur', function () {
                    if (!field.checkValidity()) {
                        field.setAttribute('aria-invalid', 'true');
                    } else {
                        field.removeAttribute('aria-invalid');
                    }
                });
                field.addEventListener('input', function () {
                    if (field.checkValidity()) {
                        field.removeAttribute('aria-invalid');
                    }
                });
            });
            form.addEventListener('submit', function () {
                var submitBtn = form.querySelector('button[type="submit"]');
                if (submitBtn && form.checkValidity()) {
                    submitBtn.disabled = true;
                }
            });
        });
    }

    // Confirmation dialogs for destructive forms
    var confirmDlg = document.getElementById('confirmActionDialog');
    var pendingForm = null;
    if (confirmDlg) {
        var confirmMsg = document.getElementById('confirmActionMessage');
        var confirmBtn = document.getElementById('confirmActionProceed');
        document.addEventListener('submit', function (e) {
            var form = e.target;
            if (!(form instanceof HTMLFormElement)) return;
            var promptText = form.getAttribute('data-confirm');
            if (!promptText || form.dataset.confirmed === '1') return;
            e.preventDefault();
            pendingForm = form;
            if (confirmMsg) confirmMsg.textContent = promptText;
            confirmDlg.showModal();
        });
        if (confirmBtn) {
            confirmBtn.addEventListener('click', function () {
                if (pendingForm) {
                    pendingForm.dataset.confirmed = '1';
                    var targetForm = pendingForm;
                    pendingForm = null;
                    confirmDlg.close();
                    targetForm.submit();
                }
            });
        }
    }

    // 4. Master checkbox, "Create campaign from selected", & Department Call Batch Modal
    function uniqueContactChecks(selector) {
        var seen = Object.create(null);
        return Array.prototype.slice.call(document.querySelectorAll(selector)).filter(function (cb) {
            var key = String(cb.value || '');
            if (!key || seen[key]) return false;
            seen[key] = true;
            return true;
        });
    }

    function isCallableContact(cb) {
        return cb.getAttribute('data-dnc') !== '1' && cb.getAttribute('data-callable') !== '0';
    }

    function updateCallBatchBadge() {
        var callBatchCountBadge = document.getElementById('callBatchCountBadge');
        if (!callBatchCountBadge) return;
        var callBatchBtn = document.getElementById('btnOpenCallBatch');
        var checked = uniqueContactChecks('.contact-select-check:checked');
        if (checked.length > 0) {
            callBatchCountBadge.textContent = String(checked.length);
        } else if (callBatchBtn) {
            callBatchCountBadge.textContent = callBatchBtn.getAttribute('data-default-count') || '0';
        }
    }

    document.addEventListener('change', function (e) {
        if (!e.target) return;
        if (e.target.id === 'selectVisibleContacts') {
            var checked = e.target.checked;
            document.querySelectorAll('.contact-select-check').forEach(function (cb) {
                cb.checked = checked && isCallableContact(cb);
            });
            updateCallBatchBadge();
            return;
        }
        if (e.target.classList && e.target.classList.contains('contact-select-check')) {
            updateCallBatchBadge();
        }
    });

    function openDeptCallBatchDialog() {
        var callBatchDlg = document.getElementById('deptCallBatchDialog');
        if (!callBatchDlg) return;
        var callBatchBtn = document.getElementById('btnOpenCallBatch');
        var checkedBoxes = uniqueContactChecks('.contact-select-check:checked');
        var eligibleChecked = checkedBoxes.filter(isCallableContact);
        if (callBatchBtn && callBatchBtn.getAttribute('data-require-selection') === '1' && eligibleChecked.length === 0) {
            window.alert('Select at least one callable call card before clicking Call.');
            return;
        }
        var allVisible = uniqueContactChecks('.contact-select-check').filter(function (cb) {
            return isCallableContact(cb);
        });
        if (checkedBoxes.length && !eligibleChecked.length) {
            window.alert('Selected contacts are no longer eligible from this department. Refresh the list and choose a callable contact.');
            return;
        }
        if (!checkedBoxes.length && !allVisible.length) {
            window.alert('No callable contacts are visible for this selection.');
            return;
        }
        var idsInput = document.getElementById('callBatchSelectedIds');
        var summaryEl = document.getElementById('callBatchSummary');
        var previewEl = document.getElementById('callBatchNumbersPreview');
        var chosen = eligibleChecked.length > 0 ? eligibleChecked : allVisible;

        if (idsInput) {
            if (eligibleChecked.length > 0) {
                idsInput.value = JSON.stringify(eligibleChecked.map(function (cb) { return Number(cb.value); }));
            } else {
                idsInput.value = '[]';
            }
        }
        if (summaryEl) {
            if (eligibleChecked.length > 0) {
                summaryEl.textContent = eligibleChecked.length + ' selected contact(s) ready to dial';
            } else {
                var totalDef = callBatchBtn ? Number(callBatchBtn.getAttribute('data-default-count') || chosen.length) : chosen.length;
                summaryEl.textContent = 'All ' + totalDef + ' filtered contact(s) auto-selected for calling';
            }
        }
        if (previewEl) {
            var nums = chosen.slice(0, 6).map(function (cb) {
                var nm = cb.getAttribute('data-name') || '';
                var ph = cb.getAttribute('data-phone') || '';
                return nm ? (nm + ' (' + ph + ')') : ph;
            });
            previewEl.textContent = nums.length
                ? (nums.join(' · ') + (chosen.length > 6 ? ' + ' + (chosen.length - 6) + ' more' : ''))
                : 'No eligible non-DNC contacts in current view.';
        }
        var agentSel = document.getElementById('cbAgentSelect');
        if (agentSel) {
            populateAgentSelect(agentSel, null, agentSel.getAttribute('data-selected') || '', '');
        }
        var campaignDrawer = document.getElementById('deptCampaignDrawer');
        if (campaignDrawer && campaignDrawer.open) campaignDrawer.close();
        callBatchDlg.showModal();
    }

    document.addEventListener('click', function (e) {
        if (e.target.closest('#btnOpenCallBatch') || e.target.closest('[data-trigger-call-batch]')) {
            openDeptCallBatchDialog();
            return;
        }
        if (e.target.closest('#btnCreateCampaignFromSelected')) {
            var ids = Array.prototype.slice.call(document.querySelectorAll('.contact-select-check:checked')).map(function (c) {
                return Number(c.value);
            });
            if (!ids.length) {
                window.alert('Select at least one contact first.');
                return;
            }
            var form = document.getElementById('campaignPrefillForm');
            var hiddenInput = document.getElementById('campaignPrefillIds');
            if (form && hiddenInput) {
                hiddenInput.value = JSON.stringify(ids);
                form.submit();
            }
        }
    });

    function parseClientTranscriptTurns(raw, leadName) {
        var trimmed = (raw || '').replace(/\r/g, '').trim();
        if (!trimmed) return [];
        if (trimmed[0] === '[' || trimmed[0] === '{') {
            try {
                var parsed = JSON.parse(trimmed);
                var items = Array.isArray(parsed) ? parsed : (parsed.transcript || parsed.transcription || parsed.messages || parsed.turns || []);
                if (Array.isArray(items) && items.length) {
                    var parsedTurns = [];
                    items.forEach(function (item) {
                        if (!item || typeof item !== 'object') return;
                        var role = String(item.role || item.speaker || item.sender || '').toLowerCase();
                        var text = String(item.text || item.message || item.content || item.utterance || '').trim();
                        if (!text) return;
                        var isAgent = /^(assistant|ai voice agent|ai agent|agent|ai|bot|model)$/.test(role);
                        var isUser = /^(user|candidate|caller|customer|human)$/.test(role);
                        parsedTurns.push({
                            role: isAgent ? 'assistant' : (isUser ? 'user' : 'system'),
                            label: isAgent ? 'AI Voice Agent' : (isUser ? (leadName || 'Candidate') : 'Transcript'),
                            text: text
                        });
                    });
                    if (parsedTurns.length) return parsedTurns;
                }
            } catch (err) {}
        }
        var out = [];
        trimmed.split(/\n+/).forEach(function (line) {
            var clean = line.trim();
            if (!clean) return;
            var m = clean.match(/^(assistant|ai voice agent|ai agent|agent|ai|bot|model|system|user|candidate|caller|customer|human)\s*:\s*(.*)$/i);
            if (m) {
                var spk = m[1].toLowerCase();
                var isAgent = /^(assistant|ai voice agent|ai agent|agent|ai|bot|model)$/.test(spk);
                var isUser = /^(user|candidate|caller|customer|human)$/.test(spk);
                out.push({
                    role: isAgent ? 'assistant' : (isUser ? 'user' : 'system'),
                    label: isAgent ? 'AI Voice Agent' : (isUser ? (leadName || 'Candidate') : 'Transcript'),
                    text: m[2].trim()
                });
            } else if (out.length) {
                out[out.length - 1].text += '\n' + clean;
            } else {
                out.push({ role: 'system', label: 'Transcript', text: clean });
            }
        });
        return out;
    }

    function bindAudioErrorFeedback(audioEl) {
        if (!audioEl || audioEl.dataset.errBound === '1') return;
        audioEl.dataset.errBound = '1';
        var findErrEl = function () {
            var parent = audioEl.parentElement;
            return parent ? parent.querySelector('.audio-error-msg') : null;
        };
        audioEl.addEventListener('error', function () {
            if (!audioEl.getAttribute('src')) return;
            var errEl = findErrEl();
            if (!errEl) return;
            errEl.textContent = 'Recording stream unavailable (check Vozon API key or call status).';
            errEl.classList.remove('hidden');
        });
        audioEl.addEventListener('canplay', function () {
            var errEl = findErrEl();
            if (errEl) {
                errEl.textContent = '';
                errEl.classList.add('hidden');
            }
        });
    }
    function initAudioPlayers(root) {
        (root || document).querySelectorAll('audio[data-audio-player]').forEach(function (audio) {
            if (audio.dataset.spaBound) return;
            audio.dataset.spaBound = '1';
            bindAudioErrorFeedback(audio);
        });
    }

    // 5. Contacts: Transcript modal & Manual AI Call modal
    var transcriptBaseLead = null;
    document.addEventListener('click', function (e) {
        var historyBtn = e.target.closest('[data-modal-call-history]');
        var btn = e.target.closest('[data-view-transcript]');
        var transcriptDialog = document.getElementById('transcriptModal');
        if ((!btn && !historyBtn) || !transcriptDialog) return;
        var lead;
        if (historyBtn && transcriptBaseLead && Array.isArray(transcriptBaseLead.call_history)) {
            var historyIndex = Number(historyBtn.getAttribute('data-modal-call-history'));
            var selectedCall = transcriptBaseLead.call_history[historyIndex];
            if (!selectedCall) return;
            lead = Object.assign({}, transcriptBaseLead, selectedCall);
        } else {
            var rowJson = btn && btn.getAttribute('data-lead-json');
            if (!rowJson) return;
            try { lead = JSON.parse(rowJson); } catch (err) { return; }
            transcriptBaseLead = lead;
        }

        document.getElementById('tModalName').textContent = lead.name || 'Candidate';
        document.getElementById('tModalMeta').textContent = (lead.phone_e164 || '') + (lead.city ? ' • ' + lead.city : '') + ' • ' + (lead.source || '');
        document.getElementById('tModalSummary').textContent = lead.interest_summary || lead.ai_notes || 'No summary recorded yet.';
        var facts = document.getElementById('tModalCallFacts');
        var factsText = document.getElementById('tModalCallFactsText');
        if (facts && factsText) {
            var parts = [lead.call_started, lead.stage || lead.call_status, lead.agent_name];
            if (lead.call_duration !== undefined) parts.push(String(lead.call_duration) + 's');
            if (lead.order_id) parts.push('Order: ' + lead.order_id);
            if (lead.interested_product) parts.push('Product: ' + lead.interested_product);
            if (lead.budget) parts.push('Budget: ' + lead.budget);
            if (lead.customer_requirement) parts.push('Requirement: ' + lead.customer_requirement);
            if (lead.interview_ready) parts.push('Interview ready: ' + lead.interview_ready);
            if (lead.analysis_reason) parts.push('Reason: ' + lead.analysis_reason);
            factsText.textContent = parts.filter(Boolean).join(' · ');
            facts.classList.toggle('hidden', !factsText.textContent);
        }
        var historyBox = document.getElementById('tModalHistoryBox');
        var historyList = document.getElementById('tModalHistory');
        var calls = Array.isArray(lead.call_history) ? lead.call_history : [];
        if (historyBox && historyList) {
            historyList.replaceChildren();
            historyBox.classList.toggle('hidden', calls.length < 2);
            calls.forEach(function (call, index) {
                var item = document.createElement('button');
                item.type = 'button';
                item.className = 'btn btn-sm ' + (Number(call.call_id) === Number(lead.call_id) ? 'btn-primary' : 'btn-secondary');
                item.setAttribute('data-modal-call-history', String(index));
                item.textContent = (call.has_recording ? '▶ ' : '') + (call.call_started || 'Call') + ' · ' + (call.call_status || 'unknown');
                historyList.appendChild(item);
            });
        }

        var audioBox = document.getElementById('tModalAudioBox');
        var audioPlayer = document.getElementById('tModalAudio');
        var audioEmpty = document.getElementById('tModalAudioEmpty');
        var audioErr = document.getElementById('tModalAudioErr');
        var audioDl = document.getElementById('tModalAudioDownload');
        if (audioErr) {
            audioErr.textContent = '';
            audioErr.classList.add('hidden');
        }
        var canPlay = Boolean(lead.call_id) && (lead.has_recording !== false);
        if (canPlay) {
            var streamUrl = '/calls/' + encodeURIComponent(lead.call_id) + '/audio';
            audioPlayer.src = streamUrl;
            audioPlayer.load();
            audioPlayer.classList.remove('hidden');
            if (audioEmpty) audioEmpty.classList.add('hidden');
            bindAudioErrorFeedback(audioPlayer);
            if (audioDl) {
                audioDl.href = streamUrl + '?download=1';
                audioDl.classList.remove('hidden');
            }
            if (audioBox) audioBox.classList.remove('hidden');
        } else {
            audioPlayer.pause();
            audioPlayer.removeAttribute('src');
            audioPlayer.classList.add('hidden');
            if (audioDl) audioDl.classList.add('hidden');
            if (audioEmpty) {
                var hasAnyRec = calls.some(function (c) { return Boolean(c && c.has_recording); });
                audioEmpty.textContent = hasAnyRec
                    ? 'No audio for this attempt — click a ▶ call in Call History below to listen.'
                    : 'No audio recording available for this call attempt.';
                audioEmpty.classList.remove('hidden');
            }
            if (audioBox) audioBox.classList.remove('hidden');
        }

        var container = document.getElementById('tModalTurns');
        container.replaceChildren();
        var turns = Array.isArray(lead.transcript_turns) && lead.transcript_turns.length
            ? lead.transcript_turns
            : parseClientTranscriptTurns(lead.transcript || '', lead.name || 'Candidate');
        if (!turns.length) {
            var empty = document.createElement('p');
            empty.className = 'text-muted';
            empty.textContent = 'No transcript turns recorded.';
            container.appendChild(empty);
        } else {
            turns.forEach(function (turn) {
                var div = document.createElement('div');
                var cls = turn.role === 'assistant' ? 'agent' : (turn.role === 'user' ? 'customer' : '');
                div.className = 'transcript-turn' + (cls ? ' ' + cls : '');
                var sp = document.createElement('div');
                sp.className = 'transcript-speaker';
                sp.textContent = turn.role === 'user' ? (lead.name || turn.label || 'Candidate') : (turn.label || 'AI Voice Agent');
                var msg = document.createElement('p');
                msg.className = 'transcript-message';
                msg.textContent = turn.text || '';
                div.appendChild(sp);
                div.appendChild(msg);
                container.appendChild(div);
            });
        }
        if (!transcriptDialog.open) transcriptDialog.showModal();
    });

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-trigger-call]');
        var aiCallDialog = document.getElementById('aiCallDialog');
        if (!btn || !aiCallDialog) return;
        var leadId = btn.getAttribute('data-lead-id');
        var leadName = btn.getAttribute('data-lead-name') || 'Candidate';
        var leadPhone = btn.getAttribute('data-lead-phone') || '';

        clearInterval(timerHandle);
        clearInterval(pollHandle);
        document.getElementById('aiCallName').textContent = leadName;
        document.getElementById('aiCallPhone').textContent = leadPhone;
        document.getElementById('aiCallStatus').textContent = 'Submitting outbound call to Vozon AI...';
        document.getElementById('aiCallNotes').textContent = 'Waiting for telephony gateway response...';
        document.getElementById('aiCallTimer').textContent = '00:00';
        var liveBox = document.getElementById('aiCallLiveBox');
        var liveAudio = document.getElementById('aiCallAudio');
        var liveTurns = document.getElementById('aiCallTurns');
        if (liveBox) liveBox.classList.add('hidden');
        if (liveAudio) { liveAudio.pause(); liveAudio.removeAttribute('src'); liveAudio.classList.add('hidden'); }
        if (liveTurns) liveTurns.replaceChildren();
        aiCallDialog.showModal();

        var secs = 0;
        timerHandle = setInterval(function () {
            secs++;
            var m = String(Math.floor(secs / 60)).padStart(2, '0');
            var s = String(secs % 60).padStart(2, '0');
            document.getElementById('aiCallTimer').textContent = m + ':' + s;
        }, 1000);

        var body = new URLSearchParams();
        body.set('lead_id', leadId || '');
        if (btn.getAttribute('data-call-department')) {
            body.set('department', btn.getAttribute('data-call-department'));
        }
        fetch('/calls/trigger', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-CSRF-Token': csrfToken(),
                'Accept': 'application/json'
            },
            body: body.toString(),
            credentials: 'same-origin'
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.agent_name) {
                    var agentMeta = ' · Agent: ' + data.agent_name + (data.agent_phone ? ' (' + data.agent_phone + ')' : ' (No phone in Vozon)');
                    document.getElementById('aiCallPhone').textContent = leadPhone + agentMeta;
                }
                document.getElementById('aiCallStatus').textContent = data.success
                    ? (data.status || 'Queued')
                    : ('Rejected: ' + (data.telecom_error || data.error || 'Call failed'));
                document.getElementById('aiCallNotes').textContent = data.ai_notes || data.transcript || '';
                if (!data.success || !data.vozon_call_id) {
                    clearInterval(timerHandle);
                    return;
                }
                var polls = 0;
                var callIdEnc = encodeURIComponent(data.vozon_call_id);
                pollHandle = setInterval(function () {
                    polls++;
                    if (polls > 30 || !aiCallDialog.open) {
                        clearInterval(pollHandle);
                        clearInterval(timerHandle);
                        return;
                    }
                    fetch('/calls/poll/' + callIdEnc, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                        .then(function (pr) { return pr.json(); })
                        .then(function (p) {
                            if (!p || !p.success) return;
                            document.getElementById('aiCallStatus').textContent = 'Vozon status: ' + (p.status || 'live');
                            if (p.has_recording && p.audio_proxy_url && liveAudio && liveBox) {
                                liveBox.classList.remove('hidden');
                                if (liveAudio.getAttribute('src') !== p.audio_proxy_url) {
                                    liveAudio.src = p.audio_proxy_url;
                                    liveAudio.load();
                                    bindAudioErrorFeedback(liveAudio);
                                }
                                liveAudio.classList.remove('hidden');
                            }
                            var pTurns = Array.isArray(p.transcript_turns) && p.transcript_turns.length
                                ? p.transcript_turns
                                : parseClientTranscriptTurns(p.transcript || '', leadName);
                            if (pTurns.length && liveTurns && liveBox) {
                                liveBox.classList.remove('hidden');
                                liveTurns.replaceChildren();
                                pTurns.forEach(function (t) {
                                    var d = document.createElement('div');
                                    d.className = 'transcript-turn ' + (t.role === 'assistant' ? 'agent' : (t.role === 'user' ? 'customer' : ''));
                                    var sp = document.createElement('div');
                                    sp.className = 'transcript-speaker';
                                    sp.textContent = t.role === 'user' ? leadName : (t.label || 'AI Voice Agent');
                                    var msg = document.createElement('p');
                                    msg.className = 'transcript-message';
                                    msg.textContent = t.text || '';
                                    d.appendChild(sp);
                                    d.appendChild(msg);
                                    liveTurns.appendChild(d);
                                });
                            }
                            if (p.is_terminal) {
                                clearInterval(pollHandle);
                                clearInterval(timerHandle);
                            }
                        })
                        .catch(function () {});
                }, 3000);
            })
            .catch(function (err) {
                clearInterval(timerHandle);
                clearInterval(pollHandle);
                document.getElementById('aiCallStatus').textContent = 'Request failed';
                document.getElementById('aiCallNotes').textContent = String(err);
            });
    });

    // 6. Vozon Agent Loader (Department Setup + Campaign Launch)
    function populateAgentSelect(selectEl, errorEl, selectedVal, filterToId) {
        if (!selectEl) return;
        selectEl.disabled = true;
        fetch('/api/v1/vozon/agents', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                selectEl.replaceChildren();
                var blank = document.createElement('option');
                blank.value = '';
                blank.textContent = 'Choose Vozon agent...';
                selectEl.appendChild(blank);
                if (!data.success || !Array.isArray(data.agents)) {
                    if (errorEl) errorEl.textContent = data.error || 'Unable to load Vozon agents.';
                    selectEl.disabled = false;
                    return;
                }
                data.agents.forEach(function (agent) {
                    if (filterToId && String(agent.id) !== String(filterToId)) return;
                    var opt = document.createElement('option');
                    opt.value = agent.id;
                    var st = String(agent.status || '');
                    var ph = String(agent.phone || '').trim();
                    var parts = [];
                    if (st) parts.push(st);
                    if (ph) parts.push(ph);
                    else if (st && !/^(draft|inactive|paused|disabled|archived|deleted)$/i.test(st)) parts.push('No phone');
                    opt.textContent = agent.name + (parts.length ? ' (' + parts.join(' · ') + ')' : '');
                    if (st && /^(draft|inactive|paused|disabled|archived|deleted)$/i.test(st)) opt.disabled = true;
                    if (selectedVal && String(selectedVal) === String(agent.id)) opt.selected = true;
                    selectEl.appendChild(opt);
                });
                selectEl.disabled = false;
            })
            .catch(function () {
                if (errorEl) errorEl.textContent = 'Check backend VOZON_API_KEY configuration.';
                selectEl.disabled = false;
            });
    }

    var cachedAgentsResponse = null;
    var cachedAgentsFetchedAt = 0;
    function applyAgentOptions(selects, data) {
        selects.forEach(function (sel) {
            var selected = sel.getAttribute('data-selected') || '';
            sel.replaceChildren();
            var defOpt = document.createElement('option');
            defOpt.value = '';
            defOpt.textContent = 'Unassigned';
            sel.appendChild(defOpt);
            if (data && data.success && Array.isArray(data.agents)) {
                data.agents.forEach(function (a) {
                    var opt = document.createElement('option');
                    opt.value = a.id;
                    var ph = String(a.phone || '').trim();
                    var parts = [];
                    if (a.status) parts.push(a.status);
                    if (ph) parts.push(ph);
                    else if (a.status && !/^(draft|inactive|paused|disabled|archived|deleted)$/i.test(a.status)) parts.push('No phone');
                    opt.textContent = a.name + (parts.length ? ' (' + parts.join(' · ') + ')' : '');
                    if (selected === String(a.id)) opt.selected = true;
                    sel.appendChild(opt);
                });
            }
        });
    }

    function initAgentSelects(root) {
        var scope = root || document;
        var deptAgentSelects = scope.querySelectorAll('.department-agent-select');
        if (deptAgentSelects.length) {
            if (cachedAgentsResponse && (Date.now() - cachedAgentsFetchedAt) < 300000) {
                applyAgentOptions(deptAgentSelects, cachedAgentsResponse);
            } else {
                fetch('/api/v1/vozon/agents', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        if (data && data.success && Array.isArray(data.agents)) {
                            cachedAgentsResponse = data;
                            cachedAgentsFetchedAt = Date.now();
                        }
                        applyAgentOptions(deptAgentSelects, data);
                    })
                    .catch(function () {});
            }
        }

        var deptAgentSelect = scope.querySelector('#deptConnectedAgentSelect');
        if (deptAgentSelect && deptAgentSelect.form && !deptAgentSelect.dataset.spaBound) {
            deptAgentSelect.dataset.spaBound = '1';
            deptAgentSelect.addEventListener('change', function () {
                deptAgentSelect.form.submit();
            });
        }

        scope.querySelectorAll('select[data-auto-submit="1"]').forEach(function (sel) {
            if (sel.dataset.spaAutoBound) return;
            sel.dataset.spaAutoBound = '1';
            sel.addEventListener('change', function () {
                if (!sel.form) return;
                var method = (sel.form.getAttribute('method') || 'get').toLowerCase();
                if (method === 'get') {
                    submitGetFormFast(sel.form);
                } else {
                    sel.form.submit();
                }
            });
        });
    }

    // 7. Campaign Wizard & Modals
    function initCampaignDialogs(root) {
        var scope = root || document;
        var campBoot = readJsonScript('campaignPageState');
        var wizardDlg = scope.querySelector('#campaignWizardDialog');
        if (campBoot && wizardDlg && !wizardDlg.dataset.spaBound) {
            wizardDlg.dataset.spaBound = '1';
        var step = 1;
        var wizardContacts = [];
        var s1 = document.getElementById('wizStep1');
        var s2 = document.getElementById('wizStep2');
        var s3 = document.getElementById('wizStep3');
        var btnBack = document.getElementById('wizBack');
        var btnNext = document.getElementById('wizNext');
        var btnSubmit = document.getElementById('wizSubmit');
        var btnSaveDraft = document.getElementById('wizSaveDraft');
        var dataTypeSel = document.getElementById('wizDataType');
        var wizardDeptSel = document.getElementById('wizDept');
        var hiddenIds = document.getElementById('wizContactIdsJson');
        var srcSelInput = document.getElementById('wizSourceSelection');
        var csvPanel = document.getElementById('wizCsvUpload');
        var csvFileInput = document.getElementById('campaignCsvFile');
        var configuredAgentFor = function (departmentName) {
            return String((campBoot.departmentAgents || {})[departmentName] || '');
        };

        var updateCampaignSourceMode = function () {
            var isCsv = dataTypeSel.value === 'CSV Upload';
            csvPanel.classList.toggle('hidden', !isCsv);
            csvFileInput.required = isCsv;
            srcSelInput.value = isCsv ? 'csv' : (dataTypeSel.value === 'Selected Contacts' && wizardContacts.length ? 'directory' : '');
            if (isCsv || dataTypeSel.value !== 'Selected Contacts') wizardContacts = [];
        };

        var renderStep = function () {
            s1.classList.toggle('hidden', step !== 1);
            s2.classList.toggle('hidden', step !== 2);
            s3.classList.toggle('hidden', step !== 3);
            btnBack.classList.toggle('hidden', step === 1);
            btnNext.classList.toggle('hidden', step === 3);
            btnSubmit.classList.toggle('hidden', step !== 3);
            btnSaveDraft.classList.toggle('hidden', step !== 3);
            wizardDlg.querySelectorAll('.campaign-wizard-steps li').forEach(function (item, index) {
                item.classList.toggle('is-current', index + 1 === step);
                item.classList.toggle('is-complete', index + 1 < step);
                if (index + 1 === step) item.setAttribute('aria-current', 'step');
                else item.removeAttribute('aria-current');
            });
            if (step === 2) {
                var box = document.getElementById('wizContactsPreview');
                box.replaceChildren();
                if (dataTypeSel.value === 'CSV Upload') {
                    var file = csvFileInput.files && csvFileInput.files[0];
                    document.getElementById('wizContactCount').textContent = file ? 'CSV ready: ' + file.name : 'No CSV selected';
                    box.textContent = 'The server will validate and import the CSV when you create the campaign. Contacts will be assigned to this campaign department.';
                } else {
                    document.getElementById('wizContactCount').textContent = wizardContacts.length + ' contacts loaded';
                    wizardContacts.slice(0, 30).forEach(function (c, i) {
                        var row = document.createElement('div');
                        row.textContent = (i + 1) + '. ' + c.name + ' (' + (c.phone_e164 || c.phone || '') + ')';
                        box.appendChild(row);
                    });
                }
            }
            if (step === 3) {
                hiddenIds.value = JSON.stringify(wizardContacts.map(function (c) { return c.id; }));
                var reviewDepartment = wizardDeptSel ? wizardDeptSel.value : campBoot.selectedDeptName;
                document.getElementById('wizRevDepartment').textContent = reviewDepartment || 'None';
                document.getElementById('wizRevAgent').textContent = configuredAgentFor(reviewDepartment) || 'Choose at launch';
                document.getElementById('wizRevName').textContent = document.getElementById('wizName').value;
                document.getElementById('wizRevSource').textContent = dataTypeSel.value;
                document.getElementById('wizRevCount').textContent = dataTypeSel.value === 'CSV Upload'
                    ? ('CSV: ' + ((csvFileInput.files && csvFileInput.files[0]) ? csvFileInput.files[0].name : ''))
                    : String(wizardContacts.length);
                populateAgentSelect(
                    document.getElementById('wizAgentSelect'),
                    document.getElementById('wizAgentError'),
                    configuredAgentFor(reviewDepartment),
                    ''
                );
            }
        };

        var openWizard = function (prefill) {
            step = 1;
            wizardContacts = prefill ? prefill.slice() : [];
            if (prefill && prefill.length) {
                if (wizardDeptSel) wizardDeptSel.value = prefill[0].department_name || '';
                dataTypeSel.value = 'Selected Contacts';
                srcSelInput.value = 'directory';
                document.getElementById('wizName').value = (prefill[0].department_name || 'Department') + ' Calling Campaign';
                document.getElementById('wizAudience').value = prefill[0].department_name || 'Selected Contacts';
            } else {
                dataTypeSel.value = 'All Department Contacts';
                srcSelInput.value = '';
                document.getElementById('wizName').value = '';
                document.getElementById('wizAudience').value = '';
            }
            csvFileInput.value = '';
            updateCampaignSourceMode();
            renderStep();
            wizardDlg.showModal();
        };

        dataTypeSel.addEventListener('change', updateCampaignSourceMode);

        document.querySelectorAll('[data-open-campaign-wizard]').forEach(function (btn) {
            btn.addEventListener('click', function () { openWizard(null); });
        });

        btnNext.addEventListener('click', function () {
            if (step === 1) {
                var dt = dataTypeSel.value;
                var campaignDept = wizardDeptSel ? wizardDeptSel.value : campBoot.selectedDeptName;
                if (!dt || !document.getElementById('wizName').value.trim() || !document.getElementById('wizAudience').value.trim()) {
                    window.alert('Select a data type and enter Campaign Name and Target Audience.');
                    return;
                }
                if (!campaignDept) {
                    window.alert('Choose a department for this campaign.');
                    return;
                }
                if (dt === 'CSV Upload') {
                    if (!csvFileInput.files || !csvFileInput.files[0]) {
                        window.alert('Choose a CSV file for this campaign.');
                        return;
                    }
                    wizardContacts = [];
                    srcSelInput.value = 'csv';
                } else if (dt === 'Selected Contacts') {
                    if (!wizardContacts.length || wizardContacts.some(function (contact) { return contact.department_name !== campaignDept; })) {
                        window.alert('Select contacts from this department in the directory first.');
                        return;
                    }
                    srcSelInput.value = 'directory';
                } else {
                    btnNext.disabled = true;
                    fetch('/campaigns/contacts?department=' + encodeURIComponent(campaignDept) + '&source=' + encodeURIComponent(dt), {
                        credentials: 'same-origin', headers: { 'Accept': 'application/json' }
                    })
                        .then(function (response) { return response.json(); })
                        .then(function (result) {
                            if (!result.success) throw new Error(result.error || 'Could not load contacts.');
                            wizardContacts = Array.isArray(result.contacts) ? result.contacts : [];
                            if (!wizardContacts.length) {
                                window.alert('No callable contacts found in this department and data source.');
                                return;
                            }
                            srcSelInput.value = 'source';
                            step = 2;
                            renderStep();
                        })
                        .catch(function (error) { window.alert(error.message || 'Could not load contacts.'); })
                        .finally(function () { btnNext.disabled = false; });
                    return;
                }
                step = 2;
                renderStep();
            } else if (step === 2) {
                if (dataTypeSel.value === 'CSV Upload' && (!csvFileInput.files || !csvFileInput.files[0])) {
                    window.alert('Choose a CSV file for this campaign.');
                    return;
                }
                if (dataTypeSel.value !== 'CSV Upload' && !wizardContacts.length) {
                    window.alert('No contacts loaded for this campaign.');
                    return;
                }
                step = 3;
                renderStep();
            }
        });
        btnBack.addEventListener('click', function () {
            if (step > 1) { step--; renderStep(); }
        });

        if (campBoot.autoOpenWizard && campBoot.prefilledContacts && campBoot.prefilledContacts.length) {
            openWizard(campBoot.prefilledContacts);
        }
        }
        if (campBoot && campBoot.autoLaunchCampaign && document.getElementById('launchCampaignDialog')) {
            openLaunchCampaignModal(campBoot.autoLaunchCampaign);
        }
    }

    function openLaunchCampaignModal(camp) {
        var launchDlg = document.getElementById('launchCampaignDialog');
        if (!launchDlg || !camp) return;
        document.getElementById('launchCampId').value = camp.id;
        document.getElementById('launchCampName').textContent = camp.name;
        document.getElementById('launchCampContacts').textContent = (camp.total_contacts || 0) + ' Contacts';
        document.getElementById('launchCampDepartment').textContent = camp.department_name || '';
        populateAgentSelect(
            document.getElementById('launchAgentSelect'),
            document.getElementById('launchAgentError'),
            ((readJsonScript('campaignPageState') || {}).departmentAgents || {})[camp.department_name] || camp.vozon_agent_id || '',
            ''
        );
        launchDlg.showModal();
    }

    document.addEventListener('click', function (e) {
        var launchBtn = e.target.closest('[data-launch-campaign]');
        if (launchBtn) {
            try { openLaunchCampaignModal(JSON.parse(launchBtn.getAttribute('data-launch-campaign') || '{}')); } catch (err) {}
            return;
        }
        var editBtn = e.target.closest('[data-edit-campaign]');
        if (editBtn) {
            var editCampDlg = document.getElementById('editCampaignDialog');
            if (!editCampDlg) return;
            try {
                var c = JSON.parse(editBtn.getAttribute('data-edit-campaign') || '{}');
                document.getElementById('editCampId').value = c.id || '';
                document.getElementById('editCampName').value = c.name || '';
                document.getElementById('editCampAudience').value = c.target_audience || '';
                document.getElementById('editCampLimit').value = c.daily_limit || 250;
                document.getElementById('editCampConcurrency').value = c.concurrency || 3;
                editCampDlg.showModal();
            } catch (err) {}
            return;
        }
        var schedBtn = e.target.closest('[data-schedule-campaign]');
        if (schedBtn) {
            var schedCampDlg = document.getElementById('scheduleCampaignDialog');
            if (!schedCampDlg) return;
            document.getElementById('schedCampId').value = schedBtn.getAttribute('data-camp-id') || '';
            document.getElementById('schedCampName').textContent = schedBtn.getAttribute('data-camp-name') || '';
            document.getElementById('schedCampDepartment').textContent = schedBtn.getAttribute('data-camp-department') || '';
            populateAgentSelect(
                document.getElementById('scheduleAgentSelect'),
                document.getElementById('scheduleAgentError'),
                ((readJsonScript('campaignPageState') || {}).departmentAgents || {})[schedBtn.getAttribute('data-camp-department') || ''] || schedBtn.getAttribute('data-camp-agent') || '',
                ''
            );
            schedCampDlg.showModal();
        }
    });

    // 8. Interview Edit Dialog
    document.addEventListener('change', function (e) {
        var control = e.target.closest('[data-save-control]');
        if (!control) return;
        var form = control.closest('[data-save-on-change]');
        if (!form) return;
        var button = form.querySelector('[data-save-button]');
        if (button) button.hidden = false;
    });

    document.addEventListener('input', function (e) {
        var control = e.target.closest('[data-save-control]');
        if (!control) return;
        var form = control.closest('[data-save-on-change]');
        var button = form && form.querySelector('[data-save-button]');
        if (button) button.hidden = false;
    });

    function openInterviewEditModal(iv, focusSchedule) {
        var ivEditDlg = document.getElementById('interviewEditDialog');
        if (!ivEditDlg || !iv) return;
        document.getElementById('ivEditId').value = iv.id || '';
        document.getElementById('ivEditStage').value = iv.stage || 'Pending Scheduling';
        var branchSel = document.getElementById('ivEditBranch');
        if (branchSel) branchSel.value = iv.branch || '';
        document.getElementById('ivEditDate').value = iv.scheduled_date || '';
        document.getElementById('ivEditTime').value = (iv.scheduled_time || '').slice(0, 5);
        document.getElementById('ivEditNotes').value = iv.interview_notes || '';
        ivEditDlg.showModal();
        if (focusSchedule) {
            var dateInput = document.getElementById('ivEditDate');
            var timeInput = document.getElementById('ivEditTime');
            var targetInput = (dateInput && dateInput.value && timeInput) ? timeInput : dateInput;
            if (targetInput) targetInput.focus();
        }
    }
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-edit-interview]');
        if (!btn) return;
        try {
            openInterviewEditModal(JSON.parse(btn.getAttribute('data-edit-interview') || '{}'), false);
        } catch (err) {}
    });

    // Slim Update Status popover dropdowns (HR Calling & HR Interview)
    var supportsPopover = typeof HTMLElement !== 'undefined' && Object.hasOwn(HTMLElement.prototype, 'popover');
    var supportsAnchorPos = typeof CSS !== 'undefined' && CSS.supports && CSS.supports('position-area: block-end');
    var supportsFocusGroup = typeof HTMLElement !== 'undefined' && ('focusGroup' in HTMLElement.prototype);
    var statusEnterOnOpen = new WeakSet();

    function statusTriggerFor(popover) {
        if (!popover || !popover.id) return null;
        return document.querySelector('[popovertarget="' + CSS.escape(popover.id) + '"]');
    }

    function positionStatusPopover(popover, trigger) {
        if (!popover || !trigger) return;
        var rect = trigger.getBoundingClientRect();
        var menuRect = popover.getBoundingClientRect();
        var menuW = menuRect.width || 190;
        var menuH = menuRect.height || 240;
        var gap = 4;
        var pad = 8;
        var top = rect.bottom + gap;
        if (top + menuH + pad > window.innerHeight && rect.top - menuH - gap >= pad) {
            top = rect.top - menuH - gap;
        }
        var left = rect.right - menuW;
        if (left < pad) left = rect.left;
        if (left + menuW + pad > window.innerWidth) {
            left = Math.max(pad, window.innerWidth - menuW - pad);
        }
        popover.style.left = Math.round(left) + 'px';
        popover.style.top = Math.round(top) + 'px';
    }

    function hideStatusPopover(popover) {
        if (!popover) return;
        if (supportsPopover) {
            if (popover.matches(':popover-open')) popover.hidePopover();
        } else {
            popover.classList.remove('is-open-fallback');
            var trigger = statusTriggerFor(popover);
            if (trigger) trigger.setAttribute('aria-expanded', 'false');
        }
    }

    function initStatusPopovers(root) {
        (root || document).querySelectorAll('.status-menu-popover').forEach(function (popover) {
            if (popover.dataset.spaBound) return;
            popover.dataset.spaBound = '1';
            var list = popover.querySelector('.status-menu-list');
            var trigger = statusTriggerFor(popover);
            if (list && !supportsFocusGroup) {
                list.setAttribute('role', 'menu');
                list.querySelectorAll('.status-menu-item').forEach(function (item) {
                    item.setAttribute('role', 'menuitem');
                });
                list.addEventListener('keydown', function (event) {
                    if (['ArrowDown', 'ArrowUp', 'Home', 'End'].indexOf(event.key) === -1) return;
                    var items = Array.prototype.slice.call(list.querySelectorAll('.status-menu-item')).filter(function (item) {
                        return !item.disabled && item.getAttribute('aria-disabled') !== 'true';
                    });
                    if (!items.length) return;
                    var current = items.indexOf(document.activeElement);
                    var next = event.key === 'Home' ? 0
                        : event.key === 'End' ? items.length - 1
                            : (current < 0 ? 0 : (current + (event.key === 'ArrowUp' ? -1 : 1) + items.length) % items.length);
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    items[next].focus({ preventScroll: true });
                }, true);
            }

            if (supportsPopover) {
                popover.addEventListener('toggle', function (e) {
                    var isOpen = e.newState === 'open';
                    if (trigger) trigger.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
                    if (isOpen) {
                        if (!supportsAnchorPos) positionStatusPopover(popover, trigger);
                        if (statusEnterOnOpen.has(popover)) {
                            statusEnterOnOpen.delete(popover);
                            var first = popover.querySelector('.status-menu-item:not(:disabled)');
                            if (first) first.focus({ preventScroll: true });
                        }
                    } else {
                        statusEnterOnOpen.delete(popover);
                    }
                });
            }

            popover.addEventListener('keydown', function (e) {
                if (e.key === 'Tab') {
                    hideStatusPopover(popover);
                } else if (e.key === 'Escape' && !supportsPopover) {
                    e.preventDefault();
                    hideStatusPopover(popover);
                    if (trigger) trigger.focus();
                }
            });

            popover.addEventListener('pointermove', function (e) {
                var item = e.target.closest('.status-menu-item');
                if (!item || document.activeElement === item) return;
                item.focus({ preventScroll: true });
            });
        });
    }

    document.addEventListener('keydown', function (e) {
        var trigger = e.target.closest('.status-menu-trigger');
        if (!trigger) return;
        var targetId = trigger.getAttribute('popovertarget');
        var popover = targetId ? document.getElementById(targetId) : null;
        if (!popover) return;
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            var isOpen = supportsPopover ? popover.matches(':popover-open') : popover.classList.contains('is-open-fallback');
            if (!isOpen) {
                statusEnterOnOpen.add(popover);
                trigger.click();
            } else {
                var first = popover.querySelector('.status-menu-item:not(:disabled)');
                if (first) first.focus({ preventScroll: true });
            }
        } else if (e.key === 'Enter' || e.key === ' ') {
            statusEnterOnOpen.add(popover);
        }
    });

    document.addEventListener('click', function (e) {
        if (!supportsPopover) {
            var trigger = e.target.closest('.status-menu-trigger');
            if (trigger) {
                var targetId = trigger.getAttribute('popovertarget');
                var pop = targetId ? document.getElementById(targetId) : null;
                if (pop) {
                    var willOpen = !pop.classList.contains('is-open-fallback');
                    document.querySelectorAll('.status-menu-popover.is-open-fallback').forEach(hideStatusPopover);
                    if (willOpen) {
                        pop.classList.add('is-open-fallback');
                        trigger.setAttribute('aria-expanded', 'true');
                        positionStatusPopover(pop, trigger);
                        if (statusEnterOnOpen.has(pop)) {
                            statusEnterOnOpen.delete(pop);
                            var firstItem = pop.querySelector('.status-menu-item:not(:disabled)');
                            if (firstItem) firstItem.focus({ preventScroll: true });
                        }
                    }
                }
                return;
            }
            if (!e.target.closest('.status-menu-popover')) {
                document.querySelectorAll('.status-menu-popover.is-open-fallback').forEach(hideStatusPopover);
            }
        }

        var schedItem = e.target.closest('.status-menu-item[data-requires-schedule="1"]');
        if (schedItem) {
            e.preventDefault();
            var parentPop = schedItem.closest('.status-menu-popover');
            hideStatusPopover(parentPop);
            try {
                var ivData = JSON.parse(schedItem.getAttribute('data-interview-json') || '{}');
                var chosenStage = schedItem.value || 'Scheduled';
                ivData.stage = chosenStage;
                if (!ivData.scheduled_date || chosenStage === 'Today Final Confirmed') {
                    ivData.scheduled_date = schedItem.getAttribute('data-default-date') || ivData.scheduled_date || '';
                }
                openInterviewEditModal(ivData, true);
            } catch (err) {}
        }
    });

    // 9. Call Ledger Accordion + Non-Disruptive Live Refresh
    document.addEventListener('click', function (e) {
        var toggleBtn = e.target.closest('[data-toggle-drawer]');
        if (!toggleBtn) return;
        var targetId = toggleBtn.getAttribute('data-toggle-drawer');
        var drawerEl = targetId ? document.getElementById(targetId) : null;
        if (!drawerEl) return;
        var willOpen = drawerEl.classList.contains('hidden');
        drawerEl.classList.toggle('hidden', !willOpen);
        toggleBtn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
    });

    function initPageButtons(root) {
        var scope = root || document;
        var callRefreshBtn = scope.querySelector('#btnRefreshCalls');
        if (callRefreshBtn && !callRefreshBtn.dataset.spaBound) {
            callRefreshBtn.dataset.spaBound = '1';
            callRefreshBtn.addEventListener('click', function () {
                callRefreshBtn.disabled = true;
                var statusEl = document.getElementById('callRefreshStatus');
                if (statusEl) statusEl.textContent = 'Syncing latest Vozon calls...';
                fetch('/calls/sync', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                        'X-CSRF-Token': csrfToken(),
                        'Accept': 'application/json'
                    },
                    body: 'quick=1',
                    credentials: 'same-origin'
                })
                    .then(function (r) { return r.json(); })
                    .then(function () {
                        navigateFast(window.location.href, false, false);
                    })
                    .catch(function () {})
                    .finally(function () {
                        callRefreshBtn.disabled = false;
                    });
            });
        }

        var testVozonBtn = scope.querySelector('#btnTestVozon');
        if (testVozonBtn && !testVozonBtn.dataset.spaBound) {
            testVozonBtn.dataset.spaBound = '1';
            testVozonBtn.addEventListener('click', function () {
                var out = document.getElementById('testVozonResult');
                out.textContent = 'Testing connection...';
                fetch('/settings/test-vozon', {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': csrfToken(), 'Accept': 'application/json' },
                    credentials: 'same-origin'
                })
                    .then(function (r) { return r.json(); })
                    .then(function (d) {
                        out.textContent = d.success
                            ? ('Connected! Found ' + d.agent_count + ' Vozon agent(s).')
                            : ('Failed: ' + (d.error || 'Unknown error'));
                    })
                    .catch(function (err) { out.textContent = 'Error: ' + String(err); });
            });
        }
    }

    // 10. Non-Disruptive Live Call & Interview Watchers
    function canSafelyAutoRefresh(allowCheckedContacts) {
        if (document.hidden || document.querySelector('dialog[open]')) return false;
        if (document.querySelector('.status-menu-popover:popover-open, .status-menu-popover.is-open-fallback')) return false;
        var focused = document.activeElement;
        if (focused && focused.matches('input, textarea, select, audio')) return false;
        if (Array.from(document.querySelectorAll('audio')).some(function (audio) { return !audio.paused; })) return false;
        if (!allowCheckedContacts && document.querySelector('.contact-select-check:checked')) return false;
        return true;
    }

    var callLivePollBusy = false;
    var callQuickSyncBusy = false;
    var lastClientQuickSyncAt = 0;
    function refreshCallViewOrNotify(root) {
        if (root.getAttribute('data-auto-refresh') === '0') {
            var refreshBtn = document.getElementById('refreshHrActivity');
            if (refreshBtn) refreshBtn.classList.remove('hidden');
            var badge = document.getElementById('liveSyncStatusBadge');
            if (badge) badge.textContent = 'New call data available';
            return;
        }
        navigateFast(window.location.href, false, false);
    }
    document.addEventListener('click', function (e) {
        if (!e.target.closest('#refreshHrActivity')) return;
        navigateFast(window.location.href, false, false);
    });
    function pollLiveCallsOnce() {
        var liveRoot = document.querySelector('[data-live-calls-root]');
        if (!liveRoot || callLivePollBusy || document.hidden) return;
        callLivePollBusy = true;
        var dept = liveRoot.getAttribute('data-dept') || '';
        var agentId = liveRoot.getAttribute('data-agent-id') || '';
        var qs = [];
        if (dept) qs.push('department=' + encodeURIComponent(dept));
        if (agentId) qs.push('agent_id=' + encodeURIComponent(agentId));
        var url = '/calls/live-status' + (qs.length ? '?' + qs.join('&') : '');

        fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json' } })
            .then(function (r) { if (!r.ok) throw new Error('Live status failed'); return r.json(); })
            .then(function (data) {
                if (!data || !data.success) return;
                var currentRoot = document.querySelector('[data-live-calls-root]');
                if (!currentRoot) return;
                var badge = document.getElementById('liveSyncStatusBadge') || document.getElementById('callRefreshStatus');
                var hrRefreshBtn = document.getElementById('refreshHrActivity');
                if (badge && !(currentRoot.getAttribute('data-auto-refresh') === '0' && hrRefreshBtn && !hrRefreshBtn.classList.contains('hidden'))) {
                    if (data.active_calls > 0) {
                        badge.textContent = 'Live · ' + data.active_calls + ' active call(s) · ' + new Date().toLocaleTimeString();
                    } else if (data.sync_ok) {
                        badge.textContent = 'Live Vozon sync active · ' + new Date().toLocaleTimeString();
                    }
                }
                var curVer = currentRoot.getAttribute('data-version') || '';
                if (data.version && data.version !== curVer && canSafelyAutoRefresh(false)) {
                    refreshCallViewOrNotify(currentRoot);
                    if (currentRoot.getAttribute('data-auto-refresh') !== '0') return;
                }
                var canSync = currentRoot.getAttribute('data-can-sync') === '1' && Boolean(data.can_sync);
                if (data.sync_due && canSync && !callQuickSyncBusy && (Date.now() - lastClientQuickSyncAt) >= 5000) {
                    callQuickSyncBusy = true;
                    lastClientQuickSyncAt = Date.now();
                    fetch('/calls/sync', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                            'X-CSRF-Token': csrfToken(),
                            'Accept': 'application/json'
                        },
                        body: 'quick=1',
                        credentials: 'same-origin'
                    })
                        .then(function (sr) { return sr.json(); })
                        .then(function (syncRes) {
                            if (!syncRes || !syncRes.success) return;
                            var latestRoot = document.querySelector('[data-live-calls-root]');
                            var latestVer = latestRoot ? (latestRoot.getAttribute('data-version') || '') : '';
                            if ((syncRes.new_calls > 0 || (syncRes.version && syncRes.version !== latestVer)) && canSafelyAutoRefresh(false)) {
                                if (latestRoot) refreshCallViewOrNotify(latestRoot);
                            }
                        })
                        .catch(function () {})
                        .finally(function () { callQuickSyncBusy = false; });
                }
            })
            .catch(function () {})
            .finally(function () { callLivePollBusy = false; });
    }
    setInterval(pollLiveCallsOnce, 4000);

    var interviewPollBusy = false;
    setInterval(function () {
        var interviewLiveRoot = document.getElementById('interviewLiveRoot');
        if (!interviewLiveRoot || interviewPollBusy || !canSafelyAutoRefresh(true)) return;
        interviewPollBusy = true;
        fetch('/interviews/live-status', { credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json' } })
            .then(function (r) { if (!r.ok) throw new Error('Refresh failed'); return r.json(); })
            .then(function (data) {
                var currentRoot = document.getElementById('interviewLiveRoot');
                if (currentRoot && data.version && data.version !== currentRoot.getAttribute('data-version')) {
                    navigateFast(window.location.href, false);
                }
            })
            .catch(function () {})
            .finally(function () { interviewPollBusy = false; });
    }, 10000);

    // 11. Instant SPA Partial Navigation & Pointer-Down Prefetching for Filters and Tabs
    var navController = null;
    var prefetchCache = new Map();
    var spaBar = null;

    function getSpaBar() {
        if (!spaBar) {
            spaBar = document.createElement('div');
            spaBar.className = 'spa-progress-bar';
            spaBar.setAttribute('aria-hidden', 'true');
            document.body.appendChild(spaBar);
        }
        return spaBar;
    }

    function isEligibleSpaUrl(urlStr) {
        if (!urlStr) return false;
        try {
            var u = new URL(urlStr, window.location.href);
            if (u.origin !== window.location.origin) return false;
            if (u.pathname === '/logout' || u.pathname === '/login' || u.pathname === '/audio' || u.pathname.indexOf('/api/') === 0) return false;
            if (u.searchParams.has('export') || u.searchParams.get('ajax') === '1') return false;
            return true;
        } catch (err) {
            return false;
        }
    }

    function fetchHtmlFast(urlStr) {
        var cached = prefetchCache.get(urlStr);
        if (cached && (Date.now() - cached.ts) < 2500) {
            prefetchCache.delete(urlStr);
            return cached.promise;
        }
        if (navController) navController.abort();
        navController = typeof AbortController !== 'undefined' ? new AbortController() : null;
        return fetch(urlStr, {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'leadops-spa' },
            signal: navController ? navController.signal : undefined
        }).then(function (resp) {
            if (!resp.ok || (resp.url && resp.url.indexOf('/login') !== -1 && urlStr.indexOf('/login') === -1)) {
                return { redirectTo: resp.url || urlStr };
            }
            return resp.text().then(function (html) {
                return { html: html, finalUrl: resp.url || urlStr };
            });
        });
    }

    function updateSidebarActive(targetUrlStr) {
        try {
            var targetUrl = new URL(targetUrlStr, window.location.href);
            document.querySelectorAll('.sidebar-nav .nav-item').forEach(function (item) {
                var itemHref = item.getAttribute('href') || '';
                if (!itemHref) return;
                var iu = new URL(itemHref, window.location.href);
                var samePath = iu.pathname === targetUrl.pathname;
                if (iu.pathname === '/department') {
                    var itemSub = iu.searchParams.get('sub_type') || '';
                    var targetSub = targetUrl.searchParams.get('sub_type') || '';
                    samePath = samePath && iu.searchParams.get('name') === targetUrl.searchParams.get('name')
                        && (itemSub === '' ? targetSub === '' : itemSub === targetSub);
                }
                item.classList.toggle('active', samePath);
            });
        } catch (err) {}
    }

    function navigateFast(urlStr, pushState, scrollTopOnNav) {
        var mainEl = document.querySelector('main.content-area');
        if (!mainEl || !isEligibleSpaUrl(urlStr)) {
            window.location.assign(urlStr);
            return;
        }
        var targetAbs = new URL(urlStr, window.location.href).toString();
        mainEl.classList.add('is-navigating');
        var bar = getSpaBar();
        var barTimer = setTimeout(function () { bar.classList.add('is-active'); }, 60);

        fetchHtmlFast(targetAbs)
            .then(function (result) {
                if (!result || result.redirectTo) {
                    window.location.assign((result && result.redirectTo) || targetAbs);
                    return;
                }
                var parser = new DOMParser();
                var doc = parser.parseFromString(result.html, 'text/html');
                var nextMain = doc.querySelector('main.content-area');
                if (!nextMain) {
                    window.location.assign(result.finalUrl || targetAbs);
                    return;
                }
                document.querySelectorAll('.status-menu-popover.is-open-fallback').forEach(hideStatusPopover);
                var currentDrawer = document.getElementById('mobileDrawer');
                if (currentDrawer && currentDrawer.open) currentDrawer.close();

                mainEl.innerHTML = nextMain.innerHTML;
                mainEl.classList.remove('is-navigating');
                if (doc.title) document.title = doc.title;

                var nextMetaCsrf = doc.querySelector('meta[name="csrf-token"]');
                var curMetaCsrf = document.querySelector('meta[name="csrf-token"]');
                if (nextMetaCsrf && curMetaCsrf) {
                    curMetaCsrf.setAttribute('content', nextMetaCsrf.getAttribute('content') || '');
                }

                var finalUrl = result.finalUrl || targetAbs;
                if (pushState) {
                    window.history.pushState({ spa: true }, '', finalUrl);
                }
                updateSidebarActive(finalUrl);
                initContentArea(mainEl);
                if (scrollTopOnNav) {
                    window.scrollTo({ top: 0, behavior: 'instant' });
                }
            })
            .catch(function (err) {
                if (err && err.name === 'AbortError') return;
                window.location.assign(targetAbs);
            })
            .finally(function () {
                clearTimeout(barTimer);
                bar.classList.remove('is-active');
                var curMain = document.querySelector('main.content-area');
                if (curMain) curMain.classList.remove('is-navigating');
            });
    }

    function submitGetFormFast(form) {
        var actionAttr = form.getAttribute('action') || window.location.pathname;
        var targetUrl = new URL(actionAttr, window.location.href);
        var fd = new FormData(form);
        targetUrl.search = '';
        fd.forEach(function (val, key) {
            var str = String(val);
            if (str !== '' || key === 'name') {
                targetUrl.searchParams.append(key, str);
            }
        });
        navigateFast(targetUrl.toString(), true, false);
    }

    document.addEventListener('pointerdown', function (e) {
        if (e.button !== 0) return;
        var link = e.target.closest('a[href]');
        if (!link) return;
        if (link.hasAttribute('download') || link.hasAttribute('data-no-spa') || link.target === '_blank') return;
        if (!link.closest('.content-area, .sidebar-nav, .topbar')) return;
        var href = link.getAttribute('href') || '';
        if (!href || href.charAt(0) === '#') return;
        if (!isEligibleSpaUrl(link.href)) return;
        var abs = new URL(link.href, window.location.href).toString();
        if (abs === window.location.href || prefetchCache.has(abs)) return;
        if (prefetchCache.size >= 4) {
            prefetchCache.clear();
        }
        var promise = fetch(abs, {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'leadops-spa' }
        }).then(function (resp) {
            if (!resp.ok || (resp.url && resp.url.indexOf('/login') !== -1 && abs.indexOf('/login') === -1)) {
                return { redirectTo: resp.url || abs };
            }
            return resp.text().then(function (html) {
                return { html: html, finalUrl: resp.url || abs };
            });
        }).catch(function () {
            prefetchCache.delete(abs);
            return null;
        });
        prefetchCache.set(abs, { ts: Date.now(), promise: promise });
    });

    document.addEventListener('click', function (e) {
        if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
        var link = e.target.closest('a[href]');
        if (!link) return;
        if (link.hasAttribute('download') || link.hasAttribute('data-no-spa') || link.target === '_blank') return;
        if (!link.closest('.content-area, .sidebar-nav, .topbar')) return;
        var href = link.getAttribute('href') || '';
        if (!href || href.charAt(0) === '#') return;
        if (!isEligibleSpaUrl(link.href)) return;
        e.preventDefault();
        var isSidebarOrTop = !!link.closest('.sidebar-nav, .topbar');
        navigateFast(link.href, true, isSidebarOrTop);
    });

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!(form instanceof HTMLFormElement)) return;
        if (form.hasAttribute('data-no-spa')) return;
        var method = (form.getAttribute('method') || 'get').toLowerCase();
        if (method !== 'get' || !form.closest('.content-area')) return;
        e.preventDefault();
        submitGetFormFast(form);
    });

    window.addEventListener('popstate', function () {
        if (document.querySelector('main.content-area')) {
            navigateFast(window.location.href, false, false);
        }
    });

    // 9. CRM Integrations & API Hub (Copy, Test Fetch, Edit Connector)
    document.addEventListener('click', function (e) {
        var copyBtn = e.target.closest('[data-copy-text]');
        if (copyBtn) {
            var text = copyBtn.getAttribute('data-copy-text') || '';
            var orig = copyBtn.textContent;
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(function () {
                    copyBtn.textContent = 'Copied!';
                    setTimeout(function () { copyBtn.textContent = orig; }, 1600);
                }).catch(function () {});
            }
            return;
        }

        var testBtn = e.target.closest('[data-test-connector]');
        if (testBtn) {
            var connId = testBtn.getAttribute('data-test-connector') || '0';
            var box = document.getElementById('connectorTestPreview');
            if (!box) return;
            box.classList.remove('hidden');
            box.textContent = 'Testing CRM endpoint...';
            testBtn.disabled = true;

            var body = new URLSearchParams();
            body.set('_csrf', csrfToken());
            body.set('connector_id', connId);

            fetch('/integrations/connectors/test', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken()
                },
                body: body.toString()
            })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    box.replaceChildren();
                    var title = document.createElement('strong');
                    if (data && data.ok) {
                        title.textContent = 'Connected (HTTP ' + (data.http_code || 200) + ') — ' + (data.total_found || 0) + ' lead(s) found.';
                        box.appendChild(title);
                        if (Array.isArray(data.preview) && data.preview.length) {
                            var pre = document.createElement('pre');
                            pre.className = 'integration-code mono mt-8';
                            pre.textContent = JSON.stringify(data.preview, null, 2);
                            box.appendChild(pre);
                        }
                    } else {
                        title.textContent = 'Test failed: ' + ((data && data.error) || 'Unable to reach CRM endpoint.');
                        box.appendChild(title);
                    }
                })
                .catch(function (err) {
                    box.textContent = 'Test failed: ' + String(err);
                })
                .finally(function () {
                    testBtn.disabled = false;
                });
            return;
        }

        var editConnBtn = e.target.closest('[data-edit-connector]');
        if (editConnBtn) {
            try {
                var c = JSON.parse(editConnBtn.getAttribute('data-edit-connector') || '{}');
                var fm = c.field_map || {};
                document.getElementById('connId').value = String(c.id || 0);
                document.getElementById('connName').value = c.name || '';
                document.getElementById('connUrl').value = c.endpoint_url || '';
                document.getElementById('connMethod').value = c.http_method || 'GET';
                document.getElementById('connAuthType').value = c.auth_type || 'none';
                document.getElementById('connAuthHeader').value = c.auth_header_name || 'X-API-Key';
                document.getElementById('connAuthSecret').value = '';
                document.getElementById('connSource').value = c.default_source || 'Client CRM';
                document.getElementById('connDataPath').value = c.data_path || '';
                document.getElementById('connInterval').value = String(c.sync_interval_minutes || 15);
                document.getElementById('connAutoCall').checked = !!c.auto_call_enabled;
                document.getElementById('connIsActive').checked = !!c.is_active;
                document.getElementById('mapName').value = fm.name || '';
                document.getElementById('mapPhone').value = fm.phone || '';
                document.getElementById('mapEmail').value = fm.email || '';
                document.getElementById('mapCity').value = fm.city || '';
                document.getElementById('mapExternalId').value = fm.external_id || '';
                document.getElementById('mapStage').value = fm.department_stage || '';
                document.getElementById('mapSource').value = fm.source || '';
                document.getElementById('mapCustomFields').value = typeof fm.custom_fields === 'string' ? fm.custom_fields : '';
                var formTitle = document.getElementById('connectorFormTitle');
                if (formTitle) formTitle.textContent = 'Edit CRM Pull Connector #' + (c.id || '');
                var resetBtn = document.getElementById('btnResetConnectorForm');
                if (resetBtn) resetBtn.classList.remove('hidden');
                var formEl = document.getElementById('crmConnectorForm');
                if (formEl) formEl.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            } catch (err) {}
            return;
        }

        if (e.target.closest('[data-reset-connector-form]')) {
            var form = document.getElementById('crmConnectorForm');
            if (form) form.reset();
            var idEl = document.getElementById('connId');
            if (idEl) idEl.value = '0';
            var resetBtn2 = document.getElementById('btnResetConnectorForm');
            if (resetBtn2) resetBtn2.classList.add('hidden');
            var formTitle2 = document.getElementById('connectorFormTitle');
            if (formTitle2) formTitle2.textContent = 'Add CRM Pull Connector';
            return;
        }

        var testWaBtn = e.target.closest('[data-test-wa-workflow]');
        if (testWaBtn) {
            var wfId = testWaBtn.getAttribute('data-test-wa-workflow') || '0';
            var phoneInput = document.getElementById('waTestPhone_' + wfId);
            var testPhone = phoneInput ? phoneInput.value.trim() : '';
            var waBox = document.getElementById('waTestPreview');
            if (!waBox) return;
            if (!testPhone) {
                waBox.classList.remove('hidden');
                waBox.textContent = 'Enter a phone number (e.g. +919876543210) next to Test Send.';
                if (phoneInput) phoneInput.focus();
                return;
            }
            waBox.classList.remove('hidden');
            waBox.textContent = 'Sending test WhatsApp webhook...';
            testWaBtn.disabled = true;

            var waBody = new URLSearchParams();
            waBody.set('_csrf', csrfToken());
            waBody.set('workflow_id', wfId);
            waBody.set('test_phone', testPhone);

            fetch('/integrations/whatsapp/test', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken()
                },
                body: waBody.toString()
            })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    waBox.replaceChildren();
                    var title = document.createElement('strong');
                    if (data && data.ok) {
                        title.textContent = 'WhatsApp Webhook Triggered (HTTP ' + (data.http_code || 200) + ')';
                        waBox.appendChild(title);
                    } else {
                        title.textContent = 'Test failed (HTTP ' + ((data && data.http_code) || 0) + '): ' + ((data && data.error) || 'Failed');
                        waBox.appendChild(title);
                    }
                    var pre = document.createElement('pre');
                    pre.className = 'integration-code mono mt-8';
                    pre.textContent = JSON.stringify({ response: data.body || '', payload_sent: data.payload || {} }, null, 2);
                    waBox.appendChild(pre);
                })
                .catch(function (err) {
                    waBox.textContent = 'Test failed: ' + String(err);
                })
                .finally(function () {
                    testWaBtn.disabled = false;
                });
            return;
        }

        var editWaBtn = e.target.closest('[data-edit-wa-workflow]');
        if (editWaBtn) {
            try {
                var w = JSON.parse(editWaBtn.getAttribute('data-edit-wa-workflow') || '{}');
                document.getElementById('waId').value = String(w.id || 0);
                document.getElementById('waName').value = w.name || '';
                document.getElementById('waLeadTypeFilter').value = w.lead_type_filter || '';
                document.getElementById('waTemplateName').value = w.template_name || '';
                document.getElementById('waTemplateLang').value = w.template_language || 'en';
                document.getElementById('waWebhookUrl').value = w.webhook_url || '';
                document.getElementById('waMethod').value = w.http_method || 'POST';
                document.getElementById('waAuthType').value = w.auth_type || 'none';
                document.getElementById('waAuthHeader').value = w.auth_header_name || 'Authorization';
                document.getElementById('waAuthSecret').value = '';
                document.getElementById('waIsActive').checked = !!w.is_active;
                var wt = document.getElementById('waFormTitle');
                if (wt) wt.textContent = 'Edit WhatsApp Workflow #' + (w.id || '');
                var rb = document.getElementById('btnResetWaForm');
                if (rb) rb.classList.remove('hidden');
                var wfEl = document.getElementById('waWorkflowForm');
                if (wfEl) wfEl.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            } catch (err) {}
            return;
        }

        if (e.target.closest('[data-reset-wa-form]')) {
            var wfForm = document.getElementById('waWorkflowForm');
            if (wfForm) wfForm.reset();
            var waIdEl = document.getElementById('waId');
            if (waIdEl) waIdEl.value = '0';
            var rb2 = document.getElementById('btnResetWaForm');
            if (rb2) rb2.classList.add('hidden');
            var wt2 = document.getElementById('waFormTitle');
            if (wt2) wt2.textContent = 'Add WhatsApp Template Webhook';
        }
    });

    function initContentArea(root) {
        var scope = root || document;
        initDialogs(scope);
        initFormsAndToggles(scope);
        initAudioPlayers(scope);
        initAgentSelects(scope);
        initCampaignDialogs(scope);
        initStatusPopovers(scope);
        initPageButtons(scope);
        updateCallBatchBadge();
        var liveRoot = scope.querySelector ? scope.querySelector('[data-live-calls-root]') : null;
        if (liveRoot && liveRoot.getAttribute('data-sync-due') === '1') {
            setTimeout(pollLiveCallsOnce, 250);
        }
    }

    initContentArea(document);
})();
