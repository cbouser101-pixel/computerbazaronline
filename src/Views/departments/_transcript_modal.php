<?php
declare(strict_types=1);
?>
<dialog id="transcriptModal" class="app-dialog wide" closedby="any" aria-labelledby="tModalName">
    <div class="dialog-header">
        <div>
            <h1 id="tModalName" class="dialog-title">Candidate Call Details</h1>
            <div id="tModalMeta" class="text-muted"></div>
        </div>
        <button type="button" class="btn btn-secondary btn-sm" data-close-dialog autofocus>Close</button>
    </div>
    <div class="dialog-body">
        <div id="tModalAudioBox" class="software-card">
            <div class="flex-between mb-12">
                <strong class="kpi-label">Call Recording</strong>
                <a id="tModalAudioDownload" href="#" class="btn btn-secondary btn-sm hidden">Download Audio</a>
            </div>
            <audio id="tModalAudio" controls preload="metadata" class="audio-player" data-audio-player></audio>
            <p id="tModalAudioEmpty" class="text-muted hidden">No audio recording available for this call attempt.</p>
            <span id="tModalAudioErr" class="text-muted audio-error-msg hidden"></span>
        </div>

        <div id="tModalHistoryBox" class="software-card hidden">
            <strong class="kpi-label mb-12">Call History (Click any attempt)</strong>
            <div id="tModalHistory" class="lead-call-history-list"></div>
        </div>

        <div id="tModalCallFacts" class="software-card hidden">
            <strong class="kpi-label">Call Details</strong>
            <p id="tModalCallFactsText" class="mt-12"></p>
        </div>

        <div class="software-card">
            <strong class="kpi-label">AI Summary</strong>
            <p id="tModalSummary" class="mt-12"></p>
        </div>

        <div class="software-card">
            <strong class="kpi-label mb-12">Conversation Transcript</strong>
            <div id="tModalTurns" class="transcript-thread"></div>
        </div>
    </div>
</dialog>
