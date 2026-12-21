<?php

// Walk padded WAV chunks so metadata alone cannot be cached as speech.
function audiofilterdHasWaveData(string $audio): bool
{
    $length = strlen($audio);
    if ($length <= 44 || substr($audio, 0, 4) !== 'RIFF' || substr($audio, 8, 4) !== 'WAVE') {
        return false;
    }

    $hasFormat = false;
    for ($offset = 12; $offset + 8 <= $length; $offset += 8 + $size + ($size % 2)) {
        $id = substr($audio, $offset, 4);
        $size = unpack('V', $audio, $offset + 4)[1];
        if ($offset + 8 + $size > $length) {
            return false;
        }
        if ($id === 'fmt ') {
            $hasFormat = $size >= 16;
        } elseif ($id === 'data') {
            return $hasFormat && $size > 0;
        }
    }
    return false;
}

/**
 * Send audio to the local audiofilterd daemon and write the processed result
 * to disk.
 *
 * @param string $sourceBinaryData       Raw audio bytes (e.g. WAV content).
 * @param array  $filters                Array of filter descriptors. Each
 *                                        element must contain a 'type' key and
 *                                        effect-specific parameters. See
 *                                        SUPPORTED_EFFECTS.md for allowed
 *                                        effect names and parameters.
 * @param string $outputFilenameWithPath Path where the processed audio will
 *                                        be written.
 * @param string $socketPath             Optional Unix socket path for the
 *                                        daemon. Defaults to /tmp/audiofilterd.sock.
 *
 * @return bool True on success.
 *
 * @throws RuntimeException If communication with the daemon fails, the daemon
 *                          reports an error, or the output cannot be written.
 */
function processAudio(
    string $sourceBinaryData,
    array $filters,
    string $outputFilenameWithPath,
    string $socketPath = '/tmp/audiofilterd.sock'
): bool {
    $request = json_encode([
        'audio_base64' => base64_encode($sourceBinaryData),
        'filters' => $filters,
    ], JSON_UNESCAPED_SLASHES);

    if ($request === false) {
        throw new RuntimeException('Failed to encode request JSON');
    }

    $socket = @stream_socket_client('unix://' . $socketPath, $errno, $errstr, 5);
    if ($socket === false) {
        throw new RuntimeException(
            "Failed to connect to daemon (errno {$errno})"
        );
    }

    stream_set_timeout($socket, 5);
    if (@fwrite($socket, $request) !== strlen($request) || !@stream_socket_shutdown($socket, STREAM_SHUT_WR)) {
        fclose($socket);
        throw new RuntimeException('Failed to send request to daemon');
    }

    $responseJson = @stream_get_contents($socket);
    $timedOut = stream_get_meta_data($socket)['timed_out'];
    fclose($socket);
    if ($timedOut) {
        throw new RuntimeException('Timed out waiting for daemon response');
    }

    if ($responseJson === false || $responseJson === '') {
        throw new RuntimeException('Empty response from daemon');
    }

    $response = json_decode($responseJson, true);
    if (!is_array($response)) {
        throw new RuntimeException('Invalid JSON response from daemon');
    }

    // Only expose a numeric code to logs, never a daemon-supplied message.
    $code = $response['error']['code'] ?? null;
    if (!is_int($code)) {
        throw new RuntimeException('Missing or invalid daemon status');
    }
    if ($code !== 0) {
        throw new RuntimeException("Daemon error {$code}");
    }

    $outputBase64 = $response['audio_base64'] ?? null;
    if (!is_string($outputBase64)) {
        throw new RuntimeException('Missing output audio in daemon response');
    }

    $outputAudio = base64_decode($outputBase64, true);
    if ($outputAudio === false) {
        throw new RuntimeException('Failed to decode output audio');
    }

    if (!audiofilterdHasWaveData($outputAudio)) {
        throw new RuntimeException('Invalid output WAV from daemon');
    }
    if (@file_put_contents($outputFilenameWithPath, $outputAudio) !== strlen($outputAudio)) {
        throw new RuntimeException('Failed to write processed audio');
    }

    return true;
}

// Keep the original command-line behaviour for quick testing.
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === realpath(__FILE__)) {
    if ($argc < 2) {
        fwrite(STDERR, "Usage: php sample_client.php <input.wav> [output.wav] [trim_ms]\n");
        exit(1);
    }

    $inputPath = $argv[1];
    $outputPath = $argv[2] ?? 'output.wav';
    $trimMs = isset($argv[3]) ? (float)$argv[3] : 250.0;

    if ($trimMs < 0) {
        fwrite(STDERR, "trim_ms must be >= 0\n");
        exit(1);
    }

    $audio = @file_get_contents($inputPath);
    if ($audio === false) {
        fwrite(STDERR, "Failed to read input file: {$inputPath}\n");
        exit(1);
    }

    $filters = [
        [
            'type' => 'trim_start',
            'milliseconds' => $trimMs,
        ],
    ];

    try {
        processAudio($audio, $filters, $outputPath);
        fwrite(STDOUT, "Wrote {$outputPath} using trim_start={$trimMs}ms\n");
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
}