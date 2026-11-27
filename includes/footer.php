<?php
/**
 * Footer with AI Voice Calling Agent Simulator Modal
 * Enterprise Light Theme - Vozon AI Outbound Calling Integration
 * Core PHP 5.6 - 8.2 Compatible
 */
?>
        </main> <!-- Close content-area -->
    </div> <!-- Close main-wrapper -->

    <!-- AI Voice Calling Simulator Modal (Enterprise Light Theme) -->
    <div id="aiCallerModal" class="modal-overlay">
        <div class="modal-container" style="max-width: 560px;">
            <!-- Modal Header -->
            <div style="background: #ffffff; padding: 18px 24px; border-bottom: 1px solid var(--border); display:flex; justify-content:space-between; align-items:center;">
                <div style="display:flex; align-items:center; gap:12px;">
                    <div style="width:36px; height:36px; border-radius:8px; background:#eff6ff; border:1px solid #bfdbfe; display:flex; align-items:center; justify-content:center; color:#2563eb; font-size:16px;">
                        📞
                    </div>
                    <div>
                        <div style="font-weight:700; font-size:15px; color:#0f172a;" id="modalCandidateName">Calling Candidate...</div>
                        <div style="font-size:12px; color:#64748b;" id="modalCandidatePhone">+91 --</div>
                    </div>
                </div>
                <div style="text-align:right;">
                    <span id="callTimer" style="font-family:monospace; font-size:14px; font-weight:700; color:#15803d; background:#dcfce7; padding:2px 8px; border-radius:4px;">00:00</span>
                    <div style="font-size:10px; color:#94a3b8; text-transform:uppercase; font-weight:700; margin-top:3px;">Vozon AI HR-CBO</div>
                </div>
            </div>

            <div style="padding: 22px; background: #ffffff;">
                <!-- Animated Audio Wave -->
                <div style="display:flex; align-items:center; justify-content:center; gap:6px; height:32px; margin-bottom:14px;">
                    <span style="width:4px; height:12px; background:#93c5fd; border-radius:2px; animation:wave 0.8s infinite ease-in-out;"></span>
                    <span style="width:4px; height:26px; background:#3b82f6; border-radius:2px; animation:wave 0.6s infinite ease-in-out;"></span>
                    <span style="width:4px; height:32px; background:#2563eb; border-radius:2px; animation:wave 1.1s infinite ease-in-out;"></span>
                    <span style="width:4px; height:18px; background:#10b981; border-radius:2px; animation:wave 0.7s infinite ease-in-out;"></span>
                    <span style="width:4px; height:28px; background:#3b82f6; border-radius:2px; animation:wave 0.9s infinite ease-in-out;"></span>
                    <span style="width:4px; height:14px; background:#93c5fd; border-radius:2px; animation:wave 0.5s infinite ease-in-out;"></span>
                </div>

                <div id="callStatusIndicator" style="text-align:center; font-size:13px; font-weight:600; color:#2563eb; margin-bottom:14px;">
                    Dialing candidate via Vozon Telephony Gateway...
                </div>

                <!-- Voice Recording Audio Player Box -->
                <div id="modalAudioBox" style="display:none; margin-bottom:14px; background:#f0fdf4; border:1px solid #bbf7d0; border-radius:6px; padding:12px;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
                        <span style="font-size:11px; text-transform:uppercase; font-weight:700; color:#15803d;">🎙️ Vozon Voice Recording:</span>
                        <a id="modalAudioDownloadLink" href="#" download class="btn btn-secondary btn-sm" style="font-size:10px; padding:2px 8px;">⬇ Download Audio</a>
                    </div>
                    <audio id="modalAudioPlayer" controls style="width:100%; height:34px;"></audio>
                </div>

                <!-- Live Conversation Transcript -->
                <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:12px; max-height:150px; overflow-y:auto; font-size:12px; color:#334155; line-height:1.5; white-space:pre-wrap; margin-bottom:16px;" id="modalTranscript">
Connecting line via Vozon Outbound API...
                </div>

                <!-- AI Decision Banner -->
                <div id="modalDecisionBox" style="display:none; background:#ecfdf5; border:1px solid #a7f3d0; border-radius:6px; padding:12px; margin-bottom:16px;">
                    <div style="font-size:11px; text-transform:uppercase; font-weight:700; color:#15803d;">Vozon Call Outcome:</div>
                    <div id="modalDecisionText" style="font-size:15px; font-weight:800; color:#065f46; margin-top:2px;"></div>
                    <div id="modalNotesText" style="font-size:12px; color:#334155; margin-top:4px;"></div>
                </div>

                <div style="display:flex; justify-content:flex-end; gap:8px;">
                    <button type="button" class="btn btn-secondary btn-sm" onclick="closeAiModal()">Close & Refresh Data</button>
                </div>
            </div>
        </div>
    </div>

    <style>
        @keyframes wave {
            0%, 100% { transform: scaleY(0.35); }
            50% { transform: scaleY(1); }
        }
    </style>

    <script>
        var callTimerInterval = null;

        function triggerAiCall(leadId, leadName, leadPhone) {
            document.getElementById('modalCandidateName').innerText = leadName || 'Candidate #' + leadId;
            document.getElementById('modalCandidatePhone').innerText = leadPhone || 'Dialing...';
            document.getElementById('modalTranscript').innerText = 'Sending outbound call request to Vozon API (api.vozon.ai)...\nGateway: LiveKit / Vobiz Telephony\nDialing ' + (leadPhone || '') + '...';
            document.getElementById('callStatusIndicator').innerText = 'Triggering Outbound Call via Vozon Voice Agent...';
            document.getElementById('modalDecisionBox').style.display = 'none';
            document.getElementById('modalAudioBox').style.display = 'none';
            document.getElementById('aiCallerModal').style.display = 'flex';

            var seconds = 0;
            clearInterval(callTimerInterval);
            document.getElementById('callTimer').innerText = '00:00';
            callTimerInterval = setInterval(function() {
                seconds++;
                var m = Math.floor(seconds / 60);
                var s = seconds % 60;
                document.getElementById('callTimer').innerText = (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
            }, 1000);

            var formData = new FormData();
            formData.append('lead_id', leadId);

            fetch('ai_caller.php', {
                method: 'POST',
                body: formData
            })
            .then(function(res) { return res.json(); })
            .then(function(data) {
                clearInterval(callTimerInterval);
                document.getElementById('modalTranscript').innerText = data.transcript;
                document.getElementById('modalDecisionText').innerText = data.status;
                document.getElementById('modalNotesText').innerText = data.ai_notes;
                document.getElementById('modalDecisionBox').style.display = 'block';

                if (data.recording_url) {
                    var audioPlayer = document.getElementById('modalAudioPlayer');
                    audioPlayer.src = data.recording_url;
                    document.getElementById('modalAudioDownloadLink').href = data.recording_url;
                    document.getElementById('modalAudioBox').style.display = 'block';
                }

                if (data.telecom_error) {
                    document.getElementById('callStatusIndicator').innerHTML = '<span style="color:#dc2626;">⚠ Vozon Telephony Rejected: ' + data.telecom_error + '</span>';
                    document.getElementById('modalDecisionBox').style.background = '#fef2f2';
                    document.getElementById('modalDecisionBox').style.borderColor = '#fecaca';
                    document.getElementById('modalDecisionText').style.color = '#991b1b';
                } else {
                    document.getElementById('callStatusIndicator').innerText = 'Vozon Voice Call Processed & Evaluated';
                    document.getElementById('modalDecisionBox').style.background = '#ecfdf5';
                    document.getElementById('modalDecisionBox').style.borderColor = '#a7f3d0';
                    document.getElementById('modalDecisionText').style.color = '#065f46';
                }

                if (data.interview_created) {
                    document.getElementById('modalNotesText').innerHTML += '<br><strong style="color:#d97706;">✨ Candidate automatically routed to Interview Pipeline!</strong>';
                }
            })
            .catch(function(err) {
                clearInterval(callTimerInterval);
                document.getElementById('callStatusIndicator').innerText = 'Call Error: ' + err;
            });
        }

        function closeAiModal() {
            var player = document.getElementById('modalAudioPlayer');
            if (player) {
                player.pause();
                player.src = '';
            }
            document.getElementById('aiCallerModal').style.display = 'none';
            window.location.reload();
        }
    </script>
    <script>
        (function() {
            function processAutomaticCallQueue() {
                fetch('auto_call_worker.php', { method: 'POST', credentials: 'same-origin' }).catch(function() {});
            }
            processAutomaticCallQueue();
            window.setInterval(processAutomaticCallQueue, 60000);
        })();
    </script>
    <script>
        (function() {
            var changed = false;
            var syncing = false;
            function refreshWhenIdle() {
                if (!changed || document.visibilityState !== 'visible') return;
                var active = document.activeElement;
                if (active && /^(INPUT|TEXTAREA|SELECT)$/.test(active.tagName)) return;
                if (document.querySelector('.modal-overlay[style*="display: flex"], .campaign-modal-overlay[style*="display: flex"]')) return;
                window.location.reload();
            }
            function syncVozonInBackground() {
                if (syncing) return;
                syncing = true;
                fetch('ai_caller.php?action=sync_vozon', { method: 'POST', credentials: 'same-origin' })
                    .then(function(response) { return response.json(); })
                    .then(function(data) {
                        if (data.success && !data.skipped && ((data.created_count || 0) > 0 || (data.names_updated || 0) > 0 || (data.call_changes || 0) > 0)) {
                            changed = true;
                            refreshWhenIdle();
                        }
                    })
                    .catch(function() {})
                    .then(function() { syncing = false; });
            }
            window.setTimeout(syncVozonInBackground, 4000);
            window.setInterval(syncVozonInBackground, 60000);
            window.setInterval(refreshWhenIdle, 5000);
        })();
    </script>
</body>
</html>
