/**
 * Multi-Format Video Player with Fallback Support - FIXED VERSION
 * Supports: HLS (.m3u8), MPEG-TS (.ts), MP4, WebM, and other HTML5 video formats
 */

class MultiFormatPlayer {
    constructor(videoElementId = 'the_streamer', modalId = 'vid_modal') {
        this.videoElement = document.getElementById(videoElementId);
        this.modal = UIkit.modal(`#${modalId}`);
        this.proxyUrl = '/proxy/stream';
        this.loadingModal = null;
        this.playback = null;
        this.modalPlayback = null;
        this.disposeActivePlayer = null;
    }

    /**
     * Try the supported players in order and cancel earlier playback.
     */
    async play(url, options = {}) {
        this.cleanup();
        const source = this.mediaUrl(url);
        if (!source || !["http:", "https:"].includes(source.protocol)) {
            this.hideLoadingModal();
            this.showFallbackModal(url, 'unknown');
            return;
        }

        const streamType = this.detectStreamType(source.href);
        const playback = { controller: new AbortController(), url, streamType };
        this.playback = playback;
        this.showLoadingModal();

        const useProxy = options.useProxy !== false;
        const streamUrl = useProxy ? this.getProxiedUrl(source.href) : source.href;
        const signal = playback.controller.signal;
        const hls = () => this.tryHLS(streamUrl, signal);
        const mpegts = () => this.tryMpegTS(streamUrl, signal);
        const videojs = () => this.tryVideoJS(streamUrl, signal);
        const native = () => this.tryNative(streamUrl, signal);

        const attempts = {
            hls: [hls, videojs, native],
            mpegts: [mpegts, () => this.tryTsToM3u8Fallback(url, useProxy, signal), videojs],
            video: [native, videojs],
            unknown: [hls, mpegts, videojs, native],
        }[streamType];

        for (const [index, attempt] of attempts.entries()) {
            if (index > 0 && (streamType === 'mpegts' || streamType === 'unknown')) {
                await this.delay(300);
            }
            if (signal.aborted) return;

            if (await attempt()) {
                if (signal.aborted) return;
                this.hideLoadingModal();
                this.modalPlayback = playback;
                this.modal.show();
                return;
            }
        }

        if (!signal.aborted) {
            this.hideLoadingModal();
            this.showFallbackModal(url, streamType);
        }
    }

    /**
     * Detect stream type from URL
     */
    detectStreamType(url) {
        const path = this.mediaUrl(url)?.pathname.toLowerCase() ?? '';

        if (path.endsWith('.m3u8') || path.includes('/hls/')) {
            return 'hls';
        }
        if (path.endsWith('.ts')) {
            return 'mpegts';
        }
        if (/\.(mp4|webm|ogg|mov)$/.test(path)) {
            return 'video';
        }
        return 'unknown';
    }

    mediaUrl(url) {
        try {
            const parsed = new URL(url, window.location.origin);
            if (parsed.origin === window.location.origin && parsed.pathname === this.proxyUrl) {
                return new URL(parsed.searchParams.get('url'));
            }
            return parsed;
        } catch {
            return null;
        }
    }

    /**
     * Get proxied URL for CORS bypass
     */
    getProxiedUrl(url) {
        const baseUrl = window.location.origin;
        return `${baseUrl}/proxy/stream?url=${encodeURIComponent(url)}`;
    }

    /**
     * Show loading modal with spinner
     */
    showLoadingModal() {
        // Create loading modal if it doesn't exist
        if (!document.getElementById('loading_modal')) {
            const modalHtml = `
                <div id="loading_modal" uk-modal>
                    <div class="uk-modal-dialog uk-modal-body uk-text-center">
                        <div uk-spinner="ratio: 2"></div>
                        <p class="uk-margin-top">Loading stream...</p>
                    </div>
                </div>
            `;
            document.body.insertAdjacentHTML('beforeend', modalHtml);
        }

        this.loadingModal = UIkit.modal('#loading_modal', {
            bgClose: false,
            escClose: false
        });
        this.loadingModal.show();
    }

    /**
     * Hide loading modal
     */
    hideLoadingModal() {
        if (this.loadingModal) {
            this.loadingModal.hide();
            this.loadingModal = null;
        }
    }

    /**
     * Add small delay between player attempts to reduce server load
     */
    async delay(ms = 500) {
        return new Promise(resolve => setTimeout(resolve, ms));
    }

    /**
     * Try .ts to .m3u8 fallback for streams that might have HLS equivalents
     */
    async tryTsToM3u8Fallback(originalUrl, useProxy, signal) {
        const hlsUrl = this.mediaUrl(originalUrl);
        if (!hlsUrl || !/\.ts$/i.test(hlsUrl.pathname)) {
            return false;
        }

        hlsUrl.pathname = hlsUrl.pathname.replace(/\.ts$/i, '.m3u8');
        const streamUrl = useProxy ? this.getProxiedUrl(hlsUrl.href) : hlsUrl.href;

        // Try HLS.js with the .m3u8 equivalent
        return this.tryHLS(streamUrl, signal);
    }

    /**
     * Give a single player ownership of its timer, events, and cleanup.
     */
    runAttempt(signal, setup) {
        if (signal.aborted) return Promise.resolve(false);

        return new Promise((resolve) => {
            let settled = false;
            let dispose = () => {};
            const active = () => !settled && !signal.aborted;

            const finish = (success) => {
                if (settled) return;

                settled = true;
                clearTimeout(timer);
                signal.removeEventListener('abort', fail);

                if (success && !signal.aborted) {
                    this.disposeActivePlayer = dispose;
                    resolve(true);
                    return;
                }

                this.disposePlayer(dispose);
                resolve(false);
            };

            const fail = () => {
                if (!settled) {
                    finish(false);
                } else if (this.disposeActivePlayer === dispose && this.playback?.controller.signal === signal) {
                    const { url, streamType } = this.playback;
                    this.stop();
                    this.showFallbackModal(url, streamType);
                }
            };
            const timer = setTimeout(fail, 8000);
            const play = async (player) => {
                if (!active()) return;

                try {
                    await player.play();
                    finish(true);
                } catch (error) {
                    // Show the player's controls when the browser requires a click.
                    finish(error?.name === 'NotAllowedError');
                }
            };

            signal.addEventListener('abort', fail, { once: true });
            try {
                setup({
                    active,
                    fail,
                    play,
                    onDispose: (callback) => { dispose = callback; },
                });
            } catch {
                fail();
            }
        });
    }

    tryHLS(url, signal) {
        if (!window.Hls || !Hls.isSupported()) return Promise.resolve(false);

        return this.runAttempt(signal, ({ fail, play, onDispose }) => {
            const video = this.videoElement;
            const hls = new Hls({
                debug: false,
                enableWorker: true,
                lowLatencyMode: true,
                backBufferLength: 90,
            });
            onDispose(() => {
                try {
                    hls.destroy();
                } finally {
                    this.resetVideo(video);
                }
            });

            hls.on(Hls.Events.MANIFEST_PARSED, () => play(video));
            hls.on(Hls.Events.ERROR, (_event, data) => {
                if (data.fatal) fail();
            });
            hls.loadSource(url);
            hls.attachMedia(video);
        });
    }

    tryMpegTS(url, signal) {
        if (!window.mpegts || !mpegts.isSupported()) return Promise.resolve(false);

        return this.runAttempt(signal, ({ fail, play, onDispose }) => {
            const video = this.videoElement;
            const player = mpegts.createPlayer({
                type: 'mse',
                isLive: true,
                url,
                hasAudio: true,
                hasVideo: true,
            }, {
                enableStashBuffer: false,
                stashInitialSize: 128,
                enableWorker: true,
                lazyLoadMaxDuration: 3 * 60,
                seekType: 'range',
            });
            const canPlay = () => play(player);
            onDispose(() => {
                video.removeEventListener('canplay', canPlay);
                try {
                    player.destroy();
                } finally {
                    this.resetVideo(video);
                }
            });

            player.on(mpegts.Events.ERROR, fail);
            video.addEventListener('canplay', canPlay, { once: true });
            player.attachMediaElement(video);
            player.load();
        });
    }

    tryVideoJS(url, signal) {
        if (!window.videojs) return Promise.resolve(false);

        return this.runAttempt(signal, ({ active, fail, play, onDispose }) => {
            const video = this.videoElement;
            const replacement = video.cloneNode(false);
            const placeholder = document.createComment('video player');
            video.before(placeholder);

            let player;
            onDispose(() => {
                try {
                    player?.dispose();
                } finally {
                    video.remove();
                    placeholder.replaceWith(replacement);
                    this.videoElement = replacement;
                }
            });

            player = videojs(video, {
                controls: true,
                autoplay: false,
                preload: 'auto',
                fluid: true,
                liveui: true,
                html5: {
                    vhs: {
                        overrideNative: true,
                        smoothQualityChange: true,
                        fastQualityChange: true,
                    },
                },
            });

            player.ready(() => {
                if (!active()) return;

                player.one('loadedmetadata', () => play(player));
                player.one('error', fail);
                const type = this.getVideoJsType(url);
                player.src(type ? { src: url, type } : { src: url });
            });
        });
    }

    tryNative(url, signal) {
        if (this.detectStreamType(url) === 'mpegts') return Promise.resolve(false);

        return this.runAttempt(signal, ({ fail, play, onDispose }) => {
            const video = this.videoElement;
            const canPlay = () => play(video);
            onDispose(() => {
                video.removeEventListener('canplay', canPlay);
                video.removeEventListener('error', fail);
                this.resetVideo(video);
            });

            video.addEventListener('canplay', canPlay, { once: true });
            video.addEventListener('error', fail, { once: true });
            video.src = url;
            video.load();
        });
    }

    /**
     * Get Video.js type from URL - IMPROVED VERSION
     */
    getVideoJsType(url) {
        const path = this.mediaUrl(url)?.pathname.toLowerCase() ?? '';
        const extension = path.split('.').pop();
        const types = {
            mp4: 'video/mp4',
            webm: 'video/webm',
            ogg: 'video/ogg',
            mov: 'video/quicktime',
            ts: 'video/mp2t',
            m3u8: 'application/x-mpegURL',
        };
        return Object.hasOwn(types, extension) ? types[extension] : null;
    }

    resetVideo(video) {
        video.pause();
        video.removeAttribute('src');
        video.load();
    }

    disposePlayer(dispose) {
        try {
            dispose?.();
        } catch {
            console.error('Could not dispose the video player.');
        }
    }

    /**
     * Show fallback modal with VLC option
     */
    showFallbackModal(url, streamType) {
        let additionalInfo = '';

        if (streamType === 'mpegts') {
            additionalInfo = '<p><strong>Note:</strong> This appears to be an MPEG-TS stream, which requires special player support.</p>';
        }

        const input = document.createElement('input');
        input.type = 'text';
        input.className = 'uk-input';
        input.readOnly = true;
        input.setAttribute('value', url);

        UIkit.modal.alert(`
            <div class="uk-text-center">
                <h3 class="uk-text-center">Unable to Play Stream</h3>
                <p>All web players failed to load this stream.</p>
                ${additionalInfo}
                <p>You can try playing it in VLC Media Player:</p>
                <div class="uk-margin">
                    ${input.outerHTML}
                </div>
                <p class="uk-text-center">Copy the URL above and paste it into VLC:<br>
                Media → Open Network Stream</p>
            </div>
        `);
    }

    cleanup() {
        this.modalPlayback = null;
        this.playback?.controller.abort();
        this.playback = null;
        const dispose = this.disposeActivePlayer;
        this.disposeActivePlayer = null;
        this.disposePlayer(dispose);
    }

    stop() {
        this.cleanup();
        this.hideLoadingModal();
        this.modal.hide();
    }

}

// Initialize the player when DOM is ready
let multiPlayer;

document.addEventListener('DOMContentLoaded', function () {
    multiPlayer = new MultiFormatPlayer('the_streamer', 'vid_modal');

    UIkit.util.on('#vid_modal', 'hide', function (event) {
        if (event.target.id === 'vid_modal' && multiPlayer?.modalPlayback) {
            multiPlayer.cleanup();
        }
    });
});

function playStream(url, useProxy = true) {
    if (!multiPlayer) {
        multiPlayer = new MultiFormatPlayer('the_streamer', 'vid_modal');
    }

    multiPlayer.play(url, { useProxy: useProxy });
}

document.addEventListener('click', function (e) {
    const streamElement = e.target.closest('.play-stream');

    if (streamElement) {
        e.preventDefault();
        const url = streamElement.getAttribute('data-stream-url');

        if (url) {
            playStream(url);
        } else {
            console.error('No data-stream-url attribute found on element');
        }
    }
});