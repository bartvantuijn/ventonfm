import './jquery';

$(document).ready(function () {
    let navigation;

    function loadSuggestions() {
        const $discovery = $('#discovery-results');

        return $.get($discovery.data('url') || window.location.pathname)
            .done(function (html) {
                $discovery.html(html);
            })
            .fail(function () {
                $discovery.find('[data-loading]').prop('hidden', true);
                $discovery.find('[data-error]').prop('hidden', false);
                $('#page-status').text('Suggestions could not be loaded. Please try again.');
            })
            .always(function () {
                $discovery.removeAttr('aria-busy');
                $('.page-heading button').prop('disabled', false);
            });
    }

    function loadPage(url, push = true, $form = null) {
        if (navigation) {
            navigation.abort();
        }

        $('main').attr('aria-busy', true);
        const multipart = $form && $form.attr('enctype') === 'multipart/form-data';
        navigation = $.ajax({
            url: $form ? $form.attr('action') : url,
            method: $form ? $form.attr('method') : 'GET',
            data: $form ? (multipart ? new FormData($form[0]) : $form.serialize()) : null,
            processData: ! multipart,
            contentType: multipart ? false : 'application/x-www-form-urlencoded; charset=UTF-8',
            headers: { 'X-VentonFM-Navigation': '1' },
        }).done(function (html) {
            const page = new DOMParser().parseFromString(html, 'text/html');
            const main = page.querySelector('main');

            if (! main) {
                window.location.href = url;

                return;
            }

            // Replace page content while the Spotify device and its audio remain connected.
            $('main').replaceWith(main);
            $('.main-nav').replaceWith(page.querySelector('.main-nav'));
            document.title = page.title;

            if (push) {
                window.history.pushState(null, '', url);
                window.scrollTo(0, 0);
            }

            if ($('#discovery-results').data('url')) {
                loadSuggestions();
            }
        }).fail(function (error, status) {
            if (status !== 'abort') {
                $('#page-status').text(error.responseJSON?.message || 'This page could not be loaded. Please try again.');
            }
        }).always(function () {
            $('main').removeAttr('aria-busy');
        });

        return navigation;
    }

    if ($('#discovery-results').data('url')) {
        loadSuggestions();
    }

    $(document).on('click', 'a[href]', function (event) {
        const url = new URL(this.href);

        if (event.button > 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey
            || this.target || this.hasAttribute('download') || url.origin !== window.location.origin
            || url.hash || url.pathname.startsWith('/spotify/')) {
            return;
        }

        event.preventDefault();
        loadPage(url.href);
    });
    $(document).on('submit', 'form[method="GET"]', function (event) {
        event.preventDefault();
        const url = new URL(this.action);
        url.search = $(this).serialize();
        loadPage(url.href);
    });
    $(document).on('submit', 'form[data-navigation-url]', function (event) {
        event.preventDefault();
        loadPage($(this).data('navigation-url'), true, $(this));
    });
    $(window).on('popstate', function () {
        loadPage(window.location.href, false);
    });

    // Likes and rejections update the current list without interrupting playback.
    $(document).on('submit', '.feedback-actions', function (event) {
        event.preventDefault();
        const $form = $(this);
        const button = event.originalEvent.submitter;
        const data = $form.serializeArray();
        data.push({ name: button.name, value: button.value });
        $form.find('button').prop('disabled', true);

        $.post($form.attr('action'), data)
            .done(function (result) {
                const reload = $('#discovery-results').length ? loadSuggestions() : loadPage(window.location.href, false);
                reload.done(function () {
                    $('#page-status').text(result.status);
                });
            })
            .fail(function () {
                $('#page-status').text('Feedback could not be saved. Please try again.');
                $form.find('button').prop('disabled', false);
            });
    });

    const $player = $('#spotify-player');
    const headers = { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content') };
    let player;
    let playerReady;
    let playbackState;
    let stateUpdatedAt;

    function initialisePlayer() {
        if (playerReady && playerReady.state() !== 'rejected') {
            return playerReady.promise();
        }

        const ready = $.Deferred();
        playerReady = ready;

        function failPlayer(message) {
            if (playerReady && playerReady !== ready) {
                return;
            }

            playbackState = null;
            playerReady = null;
            $('#player-toggle, #player-seek').prop('disabled', true);
            $('#player-message').text(message);
            ready.reject(new Error(message));
        }

        if (player) {
            player.disconnect();
        }

        window.onSpotifyWebPlaybackSDKReady = function () {
            player = new Spotify.Player({
                name: 'VentonFM',
                volume: 0.5,
                getOAuthToken: function (callback) {
                    $.ajax({ url: $player.data('token-url'), method: 'POST', headers: headers, dataType: 'json' })
                        .done(function (result) {
                            callback(result.access_token);
                        })
                        .fail(function () {
                            $('#playback-connect').prop('hidden', false);
                            failPlayer('Enable Spotify playback again in this browser.');
                        });
                },
            });

            player.addListener('ready', function (device) {
                ready.resolve(device.device_id);
            });
            player.addListener('not_ready', function () {
                failPlayer('The Spotify player disconnected. Choose a track to reconnect.');
            });
            player.addListener('player_state_changed', function (state) {
                playbackState = state;
                stateUpdatedAt = Date.now();
                $('#player-toggle, #player-seek').prop('disabled', ! state);

                if (state) {
                    const track = state.track_window.current_track;
                    $('#player-title').text(track.name);
                    $('#player-link').attr('href', /^[A-Za-z0-9]{22}$/.test(track.id) ? 'https://open.spotify.com/track/' + track.id : 'https://open.spotify.com/');
                    $('#player-toggle').prop('disabled', Boolean(state.paused ? state.disallows?.resuming : state.disallows?.pausing));
                    $('#player-seek').prop('disabled', Boolean(state.disallows?.seeking));
                    $('#player-artist').text(track.artists.map(artist => artist.name).join(', '));
                    $('#player-toggle').text(state.paused ? 'Play' : 'Pause');
                    $('#player-seek').attr('max', state.duration);
                }
            });

            ['initialization_error', 'authentication_error', 'account_error'].forEach(function (event) {
                player.addListener(event, function () {
                    $('#playback-connect').prop('hidden', false);
                    failPlayer('Spotify playback is unavailable. Check your Premium account and enable playback again.');
                });
            });
            player.addListener('playback_error', function () {
                $('#player-message').text('This track could not be played. Try another track or open it on Spotify.');
            });
            player.addListener('autoplay_failed', function () {
                $('#player-message').text('Your browser blocked playback. Press Play again to allow audio.');
            });
            player.connect().then(function (connected) {
                if (! connected) {
                    failPlayer('The Spotify player could not connect. Please try again.');
                }
            }).catch(function () {
                failPlayer('The Spotify player could not connect. Please try again.');
            });
        };

        if (window.Spotify) {
            window.onSpotifyWebPlaybackSDKReady();
        } else {
            $.getScript('https://sdk.scdn.co/spotify-player.js').fail(function () {
                failPlayer('The Spotify player could not be loaded. Check your connection or browser blockers.');
            });
        }

        return ready.promise();
    }

    $(document).on('click', '.track-play', function () {
        if (! $player.data('enabled')) {
            window.location.href = $('#playback-connect').attr('href');

            return;
        }

        const $button = $(this);
        const playlist = $button.closest('[data-similar-playlist]').attr('data-similar-playlist');
        const playlistIndex = Number($button.data('playlist-index'));
        const remainingTracks = playlist && Number.isInteger(playlistIndex)
            ? JSON.parse(playlist).slice(playlistIndex)
            : null;
        $button.prop('disabled', true);
        $('#player-message').text('Connecting to Spotify…');

        if (player) {
            player.activateElement().catch(function () {});
        }

        initialisePlayer()
            .then(function (deviceId) {
                return $.ajax({
                    url: $player.data('play-url'),
                    method: 'POST',
                    headers: headers,
                    dataType: 'json',
                    data: {
                        ...($button.data('spotify') ? { spotify_id: $button.data('spotify') } : { recording_mbid: $button.data('recording') }),
                        title: $button.data('title'),
                        artist: $button.data('artist'),
                        ...(remainingTracks ? { playlist: remainingTracks } : {}),
                        device_id: deviceId,
                    },
                });
            })
            .done(function (result) {
                $('#player-message').text(result.unavailable?.length ? `Unavailable on Spotify: ${result.unavailable.join(', ')}` : '');
            })
            .fail(function (error) {
                if (error.status === 403) {
                    $('#playback-connect').prop('hidden', false);
                }
                $('#player-message').text(error.responseJSON?.message || error.message || 'Spotify could not play this track. Please try again.');
            })
            .always(function () {
                $button.prop('disabled', false);
            });
    });

    $('#player-toggle').on('click', function () {
        player.activateElement().catch(function () {});
        player.togglePlay().catch(function () {
            $('#player-message').text('Playback could not be changed. Please try again.');
        });
    });
    $('#player-seek').on('change', function () {
        player.seek(Number($(this).val())).catch(function () {
            $('#player-message').text('Playback position could not be changed. Please try again.');
        });
    });

    setInterval(function () {
        if (! playbackState) {
            return;
        }

        const position = Math.min(playbackState.duration, playbackState.position + (playbackState.paused ? 0 : Date.now() - stateUpdatedAt));
        $('#player-seek').val(position);
        const seconds = Math.floor(position / 1000);
        $('#player-position').text(Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0'));
    }, 1000);
});
