/**
 * MedCore Hybrid AudioToText Engine
 * Combines:
 * 1) Real-time Web Speech Recognition (live interim streaming words as you speak)
 * 2) Groq Whisper Cloud STT (full recording upload for high-accuracy medical transcription)
 * 3) Direct Audio File Upload (.mp3, .wav, .m4a, .webm, .ogg)
 * 4) 1-Click Dictation for any input / textarea
 */
(function (global) {
  'use strict';

  function createAudioToText(options) {
    const opts = Object.assign({
      endpoint: (global.APP_URL || '') + '/audio-transcribe.php',
      mode: 'clinical', // 'clinical' | 'code_blue'
      language: '',     // e.g. 'bn' or 'en'
      minBytes: 800,
      minMs: 800,
      onPartial: null,  // callback(liveInterimText)
      onFinal: null,    // callback(finalText, metadata)
      onError: null,    // callback(errorMessage)
      onStatus: null,   // callback(statusString, extraData)
    }, options || {});

    // Ensure endpoint is absolute or root-relative
    if (!opts.endpoint.startsWith('http') && !opts.endpoint.startsWith('/')) {
      opts.endpoint = '/' + opts.endpoint;
    }

    let mediaRecorder = null;
    let mediaStream = null;
    let webSpeechRec = null;
    let liveCapturedText = '';
    let active = false;
    let chunks = [];
    let mime = 'audio/webm';
    let startedAt = 0;
    let tickTimer = null;

    function status(msg, extra) {
      if (typeof opts.onStatus === 'function') opts.onStatus(msg, extra);
    }

    function fail(msg) {
      if (typeof opts.onError === 'function') opts.onError(msg);
    }

    function pickMime() {
      if (typeof window.MediaRecorder === 'undefined') return '';
      const types = [
        'audio/webm;codecs=opus',
        'audio/webm',
        'audio/ogg;codecs=opus',
        'audio/mp4'
      ];
      for (let t of types) {
        if (MediaRecorder.isTypeSupported(t)) return t;
      }
      return '';
    }

    function clearTick() {
      if (tickTimer) {
        clearInterval(tickTimer);
        tickTimer = null;
      }
    }

    // Direct audio file upload (e.g. from file picker)
    async function uploadAudioFile(file) {
      if (!file) return;
      status('uploading', { bytes: file.size, filename: file.name });
      const fd = new FormData();
      fd.append('audio', file, file.name || 'audio.webm');
      fd.append('mode', opts.mode);
      fd.append('refine', '1');
      if (opts.language) fd.append('language', opts.language);

      try {
        const res = await fetch(opts.endpoint, {
          method: 'POST',
          body: fd,
          credentials: 'same-origin',
        });
        const data = await res.json();
        if (data && data.success && data.text && String(data.text).trim()) {
          const text = String(data.text).trim();
          if (typeof opts.onFinal === 'function') opts.onFinal(text, data);
          status('done', { text: text, engine: 'whisper' });
          return text;
        } else {
          const msg = (data && data.message) ? data.message : 'Transcription failed (' + res.status + ')';
          fail(msg);
          status('idle');
        }
      } catch (err) {
        fail(String(err && err.message ? err.message : err));
        status('idle');
      }
      return null;
    }

    async function uploadBlob(blob) {
      status('uploading', { bytes: blob ? blob.size : 0 });
      const fd = new FormData();
      const ext = mime.indexOf('mp4') !== -1 ? 'mp4' : (mime.indexOf('ogg') !== -1 ? 'ogg' : 'webm');
      fd.append('audio', blob, 'recording.' + ext);
      fd.append('mode', opts.mode);
      fd.append('refine', '1');
      if (opts.language) fd.append('language', opts.language);

      try {
        const res = await fetch(opts.endpoint, {
          method: 'POST',
          body: fd,
          credentials: 'same-origin',
        });
        let data = null;
        try {
          data = await res.json();
        } catch (e) {
          // If server error but Web Speech captured text, fall back gracefully!
          if (liveCapturedText.trim()) {
            if (typeof opts.onFinal === 'function') opts.onFinal(liveCapturedText.trim(), { engine: 'webspeech' });
            status('done', { text: liveCapturedText.trim(), engine: 'webspeech' });
            return;
          }
          fail('Transcription API returned non-JSON (HTTP ' + res.status + ').');
          status('idle');
          return;
        }

        if (data && data.success && data.text && String(data.text).trim()) {
          const text = String(data.text).trim();
          if (typeof opts.onFinal === 'function') opts.onFinal(text, data);
          status('done', { text: text, engine: 'whisper' });
        } else if (liveCapturedText.trim()) {
          // Fall back to live captured text if Whisper returned empty
          if (typeof opts.onFinal === 'function') opts.onFinal(liveCapturedText.trim(), { engine: 'webspeech' });
          status('done', { text: liveCapturedText.trim(), engine: 'webspeech' });
        } else if (data && data.message) {
          fail(data.message);
          status('idle');
        } else {
          fail('No clear speech detected. Speak clearly into the microphone.');
          status('idle');
        }
      } catch (err) {
        if (liveCapturedText.trim()) {
          if (typeof opts.onFinal === 'function') opts.onFinal(liveCapturedText.trim(), { engine: 'webspeech' });
          status('done', { text: liveCapturedText.trim(), engine: 'webspeech' });
          return;
        }
        fail(String(err && err.message ? err.message : err));
        status('idle');
      }
    }

    async function start() {
      if (active) return true;
      chunks = [];
      liveCapturedText = '';
      mime = pickMime();

      // 1. Initialize Browser Live Web Speech Recognition (Real-time live streaming)
      const SpeechRec = window.SpeechRecognition || window.webkitSpeechRecognition;
      if (SpeechRec) {
        try {
          webSpeechRec = new SpeechRec();
          webSpeechRec.continuous = true;
          webSpeechRec.interimResults = true;
          webSpeechRec.lang = opts.language === 'en' ? 'en-US' : (opts.language === 'bn' ? 'bn-BD' : 'en-US');
          webSpeechRec.onresult = function (event) {
            let interim = '';
            let final = '';
            for (let i = event.resultIndex; i < event.results.length; ++i) {
              if (event.results[i].isFinal) {
                final += event.results[i][0].transcript + ' ';
              } else {
                interim += event.results[i][0].transcript;
              }
            }
            if (final) liveCapturedText += final;
            const fullLive = (liveCapturedText + ' ' + interim).trim();
            if (fullLive && typeof opts.onPartial === 'function') {
              opts.onPartial(fullLive);
            }
          };
          webSpeechRec.onerror = function (e) {
            console.warn('WebSpeech API note:', e.error);
          };
          webSpeechRec.start();
        } catch (e) {
          console.warn('Live SpeechRecognition not started:', e);
        }
      }

      // 2. Initialize MediaRecorder for Whisper recording
      if (navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
        try {
          mediaStream = await navigator.mediaDevices.getUserMedia({
            audio: {
              echoCancellation: true,
              noiseSuppression: true,
              channelCount: 1,
            },
          });

          mediaRecorder = new MediaRecorder(mediaStream, mime ? { mimeType: mime } : undefined);
          mediaRecorder.ondataavailable = function (ev) {
            if (ev.data && ev.data.size > 0) chunks.push(ev.data);
          };
          mediaRecorder.onerror = function () {
            fail('MediaRecorder error');
          };
          // Request slices every 500ms to avoid empty chunk buffers
          mediaRecorder.start(500);
        } catch (err) {
          console.warn('MediaRecorder error:', err);
          if (!webSpeechRec) {
            throw err;
          }
        }
      } else if (!webSpeechRec) {
        throw new Error('Microphone audio recording not supported in this browser.');
      }

      active = true;
      startedAt = Date.now();
      status('recording', { elapsedMs: 0 });
      clearTick();
      tickTimer = setInterval(function () {
        if (!active) return;
        status('recording', { elapsedMs: Date.now() - startedAt, liveText: liveCapturedText });
      }, 250);

      return true;
    }

    function stop() {
      if (!active) {
        status('idle');
        return;
      }
      active = false;
      clearTick();

      const elapsed = startedAt ? (Date.now() - startedAt) : 0;
      const recorder = mediaRecorder;
      mediaRecorder = null;

      // Stop Web Speech
      if (webSpeechRec) {
        try { webSpeechRec.stop(); } catch (e) {}
        webSpeechRec = null;
      }

      const finish = function () {
        if (mediaStream) {
          mediaStream.getTracks().forEach(function (t) { t.stop(); });
          mediaStream = null;
        }

        const blob = new Blob(chunks, { type: mime || 'audio/webm' });
        chunks = [];

        // If we captured live speech from Web Speech, or audio blob is good
        if (blob && blob.size >= opts.minBytes) {
          uploadBlob(blob);
        } else if (liveCapturedText.trim()) {
          // If recording was short but speech recognition caught words, use it!
          if (typeof opts.onFinal === 'function') opts.onFinal(liveCapturedText.trim(), { engine: 'webspeech' });
          status('done', { text: liveCapturedText.trim(), engine: 'webspeech' });
        } else {
          fail('Recording too brief. Please speak into the mic for at least 1-2 seconds.');
          status('idle');
        }
      };

      if (recorder && recorder.state !== 'inactive') {
        recorder.onstop = finish;
        try { recorder.requestData(); } catch (e) {}
        try { recorder.stop(); } catch (e) { finish(); }
      } else {
        finish();
      }
    }

    return {
      start: start,
      stop: stop,
      uploadAudioFile: uploadAudioFile,
      isActive: function () { return active; },
      getLiveText: function () { return liveCapturedText; }
    };
  }

  // Quick 1-Click Dictation binder for any input / textarea
  function attachDictation(btnElementOrId, targetInputOrId, options) {
    const btn = typeof btnElementOrId === 'string' ? document.getElementById(btnElementOrId) : btnElementOrId;
    const target = typeof targetInputOrId === 'string' ? document.getElementById(targetInputOrId) : targetInputOrId;
    if (!btn || !target) return null;

    let client = null;
    let isRecording = false;
    let baseValue = '';
    const originalHtml = btn.innerHTML;

    client = createAudioToText(Object.assign({
      onPartial: function (text) {
        target.value = baseValue ? (baseValue + ' ' + text) : text;
      },
      onFinal: function (text) {
        target.value = baseValue ? (baseValue + ' ' + text) : text;
        btn.innerHTML = originalHtml;
        btn.classList.remove('mc-btn-danger');
        isRecording = false;
      },
      onError: function (msg) {
        console.warn('Dictation error:', msg);
        btn.innerHTML = originalHtml;
        btn.classList.remove('mc-btn-danger');
        isRecording = false;
      },
      onStatus: function (st) {
        if (st === 'uploading') {
          btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Transcribing...';
        }
      }
    }, options || {}));

    btn.addEventListener('click', function (e) {
      e.preventDefault();
      if (!isRecording) {
        baseValue = (target.value || '').trim();
        client.start().then(function () {
          isRecording = true;
          btn.classList.add('mc-btn-danger');
          btn.innerHTML = '<i class="bi bi-stop-circle-fill"></i> Listening... (Click to Stop)';
        }).catch(function (err) {
          alert('Microphone permission required for voice dictation.');
        });
      } else {
        client.stop();
        btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Processing...';
        btn.disabled = true;
        setTimeout(function () { btn.disabled = false; }, 2000);
      }
    });

    return client;
  }

  async function uploadAudioFile(file, options) {
    if (!file) throw new Error('No audio file selected.');
    const opts = Object.assign({
      endpoint: (global.APP_URL || '') + '/audio-transcribe.php',
      mode: 'clinical',
      language: '',
    }, options || {});
    if (!opts.endpoint.startsWith('http') && !opts.endpoint.startsWith('/')) {
      opts.endpoint = '/' + opts.endpoint;
    }
    const fd = new FormData();
    fd.append('audio', file, file.name || 'audio.webm');
    fd.append('mode', opts.mode);
    fd.append('refine', '1');
    if (opts.language) fd.append('language', opts.language);

    const res = await fetch(opts.endpoint, {
      method: 'POST',
      body: fd,
      credentials: 'same-origin',
    });
    const data = await res.json().catch(function () { return null; });
    if (!res.ok || !data || !data.success || !data.text) {
      throw new Error((data && data.message) ? data.message : ('Transcription failed (HTTP ' + res.status + ')'));
    }
    return data;
  }

  global.MedCoreAudioToText = {
    create: createAudioToText,
    attachDictation: attachDictation,
    uploadAudioFile: uploadAudioFile
  };
})(typeof window !== 'undefined' ? window : this);
