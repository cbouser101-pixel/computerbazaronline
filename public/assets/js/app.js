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

    // 1. Light-dismiss fallback for <dialog closedby="any"> when unsupported
    if (typeof HTMLDialogElement !== 'undefined' && !('closedBy' in HTMLDialogElement.prototype)) {
        var outside = function (e, dialog) {
            var r = dialog.getBoundingClientRect();
            return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
        };
        document.querySelectorAll('dialog[closedby="any"]').forEach(function (dialog) {
            var pressedOutside = false;
            dialog.addEventListener('pointerdown', function (e) {
                pressedOutside = outside(e, dialog);
            });
            dialog.addEventListener('pointerup', function (e) {
                if (pressedOutside && outside(e, dialog)) dialog.close();
            });
        });
    }

    document.querySelectorAll('dialog').forEach(function (dialog) {
        dialog.addEventListener('close', function () {
            dialog.returnValue = '';
            var audio = dialog.querySelector('audio');
            if (audio) {
                audio.pause();
                audio.removeAttribute('src');
            }
        });
    });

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
    document.querySelectorAll('[data-toggle-password]').forEach(function (btn) {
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

    document.querySelectorAll('form[data-validate="true"]').forEach(function (form) {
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
    var selectAllBox = document.getElementById('selectVisibleContacts');
    var callBatchBtn = document.getElementById('btnOpenCallBatch');
    var callBatchCountBadge = document.getElementById('callBatchCountBadge');
    var callBatchDlg = document.getElementById('deptCallBatchDialog');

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
        if (!callBatchCountBadge) return;
        var checked = uniqueContactChecks('.contact-select-check:checked');
        if (checked.length > 0) {
            callBatchCountBadge.textContent = String(checked.length);
        } else if (callBatchBtn) {
            callBatchCountBadge.textContent = callBatchBtn.getAttribute('data-default-count') || '0';
        }
    }

    if (selectAllBox) {
        selectAllBox.addEventListener('change', function () {
            document.querySelectorAll('.contact-select-check').forEach(function (cb) {
                cb.checked = selectAllBox.checked && isCallableContact(cb);
            });
            updateCallBatchBadge();
        });
    }
    document.addEventListener('change', function (e) {
        if (e.target && e.target.classList && e.target.classList.contains('contact-select-check')) {
            updateCallBatchBadge();
        }
    });

    function openDeptCallBatchDialog() {
        if (!callBatchDlg) return;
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

    if (callBatchBtn) {
        callBatchBtn.addEventListener('click', openDeptCallBatchDialog);
    }
    document.addEventListener('click', function (e) {
        if (e.target.closest('[data-trigger-call-batch]')) {
            openDeptCallBatchDialog();
        }
    });

    var createCampFromSelBtn = document.getElementById('btnCreateCampaignFromSelected');
    if (createCampFromSelBtn) {
        createCampFromSelBtn.addEventListener('click', function () {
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
        });
    }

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
    document.querySelectorAll('audio[data-audio-player]').forEach(bindAudioErrorFeedback);

    // 5. Contacts: Transcript modal & Manual AI Call modal
    var transcriptDialog = document.getElementById('transcriptModal');
    var transcriptBaseLead = null;
    document.addEventListener('click', function (e) {
        var historyBtn = e.target.closest('[data-modal-call-history]');
        var btn = e.target.closest('[data-view-transcript]');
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
            var parts = [lead.call_started, lead.call_status, lead.agent_name];
            if (lead.call_duration !== undefined) parts.push(String(lead.call_duration) + 's');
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

    var aiCallDialog = document.getElementById('aiCallDialog');
    var timerHandle = null;
    var pollHandle = null;
    if (aiCallDialog) {
        aiCallDialog.addEventListener('close', function () {
            clearInterval(timerHandle);
            clearInterval(pollHandle);
        });
    }
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-trigger-call]');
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
                    opt.textContent = agent.name + (st ? ' (' + st + ')' : '');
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

    var deptAgentSelects = document.querySelectorAll('.department-agent-select');
    if (deptAgentSelects.length) {
        fetch('/api/v1/vozon/agents', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                deptAgentSelects.forEach(function (sel) {
                    var selected = sel.getAttribute('data-selected') || '';
                    sel.replaceChildren();
                    var defOpt = document.createElement('option');
                    defOpt.value = '';
                    defOpt.textContent = 'Unassigned';
                    sel.appendChild(defOpt);
                    if (data.success && Array.isArray(data.agents)) {
                        data.agents.forEach(function (a) {
                            var opt = document.createElement('option');
                            opt.value = a.id;
                            opt.textContent = a.name + (a.status ? ' (' + a.status + ')' : '');
                            if (selected === String(a.id)) opt.selected = true;
                            sel.appendChild(opt);
                        });
                    }
                });
            })
            .catch(function () {});
    }

    var deptAgentSelect = document.getElementById('deptConnectedAgentSelect');
    if (deptAgentSelect && deptAgentSelect.form) {
        deptAgentSelect.addEventListener('change', function () {
            deptAgentSelect.form.submit();
        });
    }

    // 7. Campaign Wizard & Modals
    var campBoot = readJsonScript('campaignPageState');
    var wizardDlg = document.getElementById('campaignWizardDialog');
    if (campBoot && wizardDlg) {
        var step = 1;
        var wizardContacts = [];
        var s1 = document.getElementById('wizStep1');
        var s2 = document.getElementById('wizStep2');
        var s3 = document.getElementById('wizStep3');
        var btnBack = document.getElementById('wizBack');
        var btnNext = document.getElementById('wizNext');
        var btnSubmit = document.getElementById('wizSubmit');
        var dataTypeSel = document.getElementById('wizDataType');
        var wizardDeptSel = document.getElementById('wizDept');
        var hiddenIds = document.getElementById('wizContactIdsJson');
        var srcSelInput = document.getElementById('wizSourceSelection');
        var csvPanel = document.getElementById('wizCsvUpload');
        var csvFileInput = document.getElementById('campaignCsvFile');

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
                document.getElementById('wizRevName').textContent = document.getElementById('wizName').value;
                document.getElementById('wizRevSource').textContent = dataTypeSel.value;
                document.getElementById('wizRevCount').textContent = dataTypeSel.value === 'CSV Upload'
                    ? ('CSV: ' + ((csvFileInput.files && csvFileInput.files[0]) ? csvFileInput.files[0].name : ''))
                    : String(wizardContacts.length);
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
                dataTypeSel.value = '';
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

    var launchDlg = document.getElementById('launchCampaignDialog');
    if (launchDlg) {
        var openLaunch = function (camp) {
            document.getElementById('launchCampId').value = camp.id;
            document.getElementById('launchCampName').textContent = camp.name;
            document.getElementById('launchCampContacts').textContent = (camp.total_contacts || 0) + ' Contacts';
            document.getElementById('launchCampDepartment').textContent = camp.department_name || '';
            populateAgentSelect(
                document.getElementById('launchAgentSelect'),
                document.getElementById('launchAgentError'),
                camp.vozon_agent_id || '',
                ''
            );
            launchDlg.showModal();
        };
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-launch-campaign]');
            if (!btn) return;
            try { openLaunch(JSON.parse(btn.getAttribute('data-launch-campaign') || '{}')); } catch (err) {}
        });
        if (campBoot && campBoot.autoLaunchCampaign) {
            openLaunch(campBoot.autoLaunchCampaign);
        }
    }

    var editCampDlg = document.getElementById('editCampaignDialog');
    if (editCampDlg) {
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-edit-campaign]');
            if (!btn) return;
            try {
                var c = JSON.parse(btn.getAttribute('data-edit-campaign') || '{}');
                document.getElementById('editCampId').value = c.id || '';
                document.getElementById('editCampName').value = c.name || '';
                document.getElementById('editCampAudience').value = c.target_audience || '';
                document.getElementById('editCampLimit').value = c.daily_limit || 250;
                document.getElementById('editCampConcurrency').value = c.concurrency || 3;
                editCampDlg.showModal();
            } catch (err) {}
        });
    }

    var schedCampDlg = document.getElementById('scheduleCampaignDialog');
    if (schedCampDlg) {
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-schedule-campaign]');
            if (!btn) return;
            document.getElementById('schedCampId').value = btn.getAttribute('data-camp-id') || '';
            document.getElementById('schedCampName').textContent = btn.getAttribute('data-camp-name') || '';
            document.getElementById('schedCampDepartment').textContent = btn.getAttribute('data-camp-department') || '';
            populateAgentSelect(
                document.getElementById('scheduleAgentSelect'),
                document.getElementById('scheduleAgentError'),
                btn.getAttribute('data-camp-agent') || '',
                ''
            );
            schedCampDlg.showModal();
        });
    }

    // 8. Interview Edit Dialog
    var ivEditDlg = document.getElementById('interviewEditDialog');
    if (ivEditDlg) {
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-edit-interview]');
            if (!btn) return;
            try {
                var iv = JSON.parse(btn.getAttribute('data-edit-interview') || '{}');
                document.getElementById('ivEditId').value = iv.id || '';
                document.getElementById('ivEditStage').value = iv.stage || 'Pending Scheduling';
                document.getElementById('ivEditDate').value = iv.scheduled_date || '';
                document.getElementById('ivEditTime').value = (iv.scheduled_time || '').slice(0, 5);
                document.getElementById('ivEditNotes').value = iv.interview_notes || '';
                ivEditDlg.showModal();
            } catch (err) {}
        });
    }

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

    var callRefreshBtn = document.getElementById('btnRefreshCalls');
    if (callRefreshBtn) {
        var refreshCalls = function () {
            var url = window.location.pathname + window.location.search + (window.location.search ? '&' : '?') + 'ajax=1';
            fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (data && data.summary) {
                        document.getElementById('metricTotal').textContent = data.summary.total;
                        document.getElementById('metricDone').textContent = data.summary.done;
                        document.getElementById('metricAvg').textContent = data.summary.avg_duration;
                        document.getElementById('metricInbound').textContent = data.summary.inbound;
                    }
                    var statusEl = document.getElementById('callRefreshStatus');
                    if (statusEl) statusEl.textContent = 'Synced at ' + new Date().toLocaleTimeString();
                })
                .catch(function () {});
        };
        callRefreshBtn.addEventListener('click', refreshCalls);
    }

    // 10. Settings: Test Vozon API Connectivity
    var interviewLiveRoot = document.getElementById('interviewLiveRoot');
    if (interviewLiveRoot) {
        var interviewPollBusy = false;
        setInterval(function () {
            if (interviewPollBusy || document.hidden || document.querySelector('dialog[open]')) return;
            var focused = document.activeElement;
            if (focused && focused.matches('input, textarea, select, audio')) return;
            if (Array.from(document.querySelectorAll('audio')).some(function (audio) { return !audio.paused; })) return;
            interviewPollBusy = true;
            fetch('/interviews/live-status', { credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json' } })
                .then(function (r) { if (!r.ok) throw new Error('Refresh failed'); return r.json(); })
                .then(function (data) {
                    if (data.version && data.version !== interviewLiveRoot.getAttribute('data-version')) window.location.reload();
                })
                .catch(function () {})
                .finally(function () { interviewPollBusy = false; });
        }, 15000);
    }

    // 11. Settings: Test Vozon API Connectivity
    var testVozonBtn = document.getElementById('btnTestVozon');
    if (testVozonBtn) {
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
})();
