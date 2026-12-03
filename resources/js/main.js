import './jquery';

$(document).ready(function () {
    const $discovery = $('#discovery-results');

    if (! $discovery.length) {
        return;
    }

    function loadSuggestions() {
        return $.get($discovery.data('url') || window.location.pathname)
            .done(function (html) {
                $discovery.html(html);
            })
            .fail(function () {
                $discovery.find('[data-loading]').prop('hidden', true);
                $discovery.find('[data-error]').prop('hidden', false);
                $('#discovery-status').text('Suggestions could not be loaded. Please try again.');
            })
            .always(function () {
                $discovery.removeAttr('aria-busy');
                $('.page-heading button').prop('disabled', false);
            });
    }

    if ($discovery.data('url')) {
        loadSuggestions();
    }

    // Keep playback running while likes and rejections update the list.
    $discovery.on('submit', '.feedback-actions', function (event) {
        event.preventDefault();
        const $form = $(this);
        const button = event.originalEvent.submitter;
        const data = $form.serializeArray();
        data.push({ name: button.name, value: button.value });
        $form.find('button').prop('disabled', true);

        $.post($form.attr('action'), data)
            .done(function (result) {
                $('#discovery-status').text(result.status);
                loadSuggestions();
            })
            .fail(function () {
                $('#discovery-status').text('Feedback could not be saved. Please try again.');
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

    $discovery.on('click', '.track-play', function () {
        if (! $player.data('enabled')) {
            window.location.href = $('#playback-connect').attr('href');

            return;
        }

        const $button = $(this);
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
                    data: { recording_mbid: $button.data('recording'), device_id: deviceId },
                });
            })
            .done(function () {
                $('#player-message').text('');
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
