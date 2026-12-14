<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace core_auth\tests;

/**
 * A software WebAuthn authenticator for tests.
 *
 * It holds a real P-256 key pair and produces real attestation ("none" format) and assertion responses, in the JSON
 * shape the core_auth/passkey module sends, so that the WebAuthn library verifies real signatures.
 *
 * @package    core_auth
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class passkey_authenticator {
    /** @var int Flag: user present. */
    public const FLAG_UP = 0x01;

    /** @var int Flag: user verified. */
    public const FLAG_UV = 0x04;

    /** @var int Flag: backup eligible. */
    public const FLAG_BE = 0x08;

    /** @var int Flag: attested credential data included. */
    private const FLAG_AT = 0x40;

    /** @var \OpenSSLAsymmetricKey The private key. */
    private \OpenSSLAsymmetricKey $key;

    /** @var string The raw credential id. */
    public readonly string $credentialid;

    /** @var string The raw user handle given at registration. */
    public string $userhandle = '';

    /** @var int The signature counter. */
    public int $signcount = 0;

    /**
     * Constructor.
     *
     * @param string $rpid The relying party id.
     * @param string $origin The origin the browser reports.
     */
    public function __construct(
        /** @var string The relying party id. */
        public string $rpid = 'www.example.com',
        /** @var string The origin the browser reports. */
        public string $origin = 'https://www.example.com',
    ) {
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->credentialid = random_bytes(32);
    }

    /**
     * Answers navigator.credentials.create() options.
     *
     * @param \stdClass $options The options from manager::get_registration_options().
     * @param int $flags The authenticator data flags (attested credential data is always added).
     * @param string|null $type Overrides the client data type.
     * @return string The JSON response.
     */
    public function create(\stdClass $options, int $flags = self::FLAG_UP | self::FLAG_UV, ?string $type = null): string {
        $this->userhandle = $options->publicKey->user->id->getBinaryString();
        $clientdata = $this->client_data($type ?? 'webauthn.create', $options->publicKey->challenge->getBinaryString());

        $details = openssl_pkey_get_details($this->key);
        $cosekey = self::cbor_map([
            [1, 2],
            [3, -7],
            [-1, 1],
            [-2, self::cbor_bytes(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT))],
            [-3, self::cbor_bytes(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT))],
        ]);
        $authdata = hash('sha256', $this->rpid, true) . chr($flags | self::FLAG_AT) . pack('N', $this->signcount)
            . str_repeat("\0", 16) . pack('n', strlen($this->credentialid)) . $this->credentialid . $cosekey;
        $attestation = self::cbor_map([
            [self::cbor_text('fmt'), self::cbor_text('none')],
            [self::cbor_text('attStmt'), self::cbor_map([])],
            [self::cbor_text('authData'), self::cbor_bytes($authdata)],
        ]);

        return json_encode([
            'id' => base64_encode($this->credentialid),
            'clientDataJSON' => base64_encode($clientdata),
            'attestationObject' => base64_encode($attestation),
        ]);
    }

    /**
     * Answers navigator.credentials.get() options.
     *
     * @param \stdClass $options The options from manager::get_login_options().
     * @param int $flags The authenticator data flags.
     * @param string|null $userhandle Overrides the user handle.
     * @param string|null $type Overrides the client data type.
     * @return string The JSON response.
     */
    public function get(
        \stdClass $options,
        int $flags = self::FLAG_UP | self::FLAG_UV,
        ?string $userhandle = null,
        ?string $type = null,
    ): string {
        $clientdata = $this->client_data($type ?? 'webauthn.get', $options->publicKey->challenge->getBinaryString());
        $authdata = hash('sha256', $this->rpid, true) . chr($flags) . pack('N', $this->signcount);
        openssl_sign($authdata . hash('sha256', $clientdata, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return json_encode([
            'id' => base64_encode($this->credentialid),
            'clientDataJSON' => base64_encode($clientdata),
            'authenticatorData' => base64_encode($authdata),
            'signature' => base64_encode($signature),
            'userHandle' => base64_encode($userhandle ?? $this->userhandle),
        ]);
    }

    /**
     * Builds the client data JSON.
     *
     * @param string $type
     * @param string $challenge The raw challenge.
     * @return string
     */
    private function client_data(string $type, string $challenge): string {
        return json_encode([
            'type' => $type,
            'challenge' => rtrim(strtr(base64_encode($challenge), '+/', '-_'), '='),
            'origin' => $this->origin,
            'crossOrigin' => false,
        ]);
    }

    /**
     * Encodes a CBOR map whose keys and values are integers or already encoded items.
     *
     * @param array $pairs List of [key, value] pairs.
     * @return string
     */
    private static function cbor_map(array $pairs): string {
        $encoded = self::cbor_head(5, count($pairs));
        foreach ($pairs as [$key, $value]) {
            $encoded .= (is_int($key) ? self::cbor_int($key) : $key) . (is_int($value) ? self::cbor_int($value) : $value);
        }
        return $encoded;
    }

    /**
     * Encodes a CBOR integer.
     *
     * @param int $value
     * @return string
     */
    private static function cbor_int(int $value): string {
        return $value >= 0 ? self::cbor_head(0, $value) : self::cbor_head(1, -1 - $value);
    }

    /**
     * Encodes a CBOR byte string.
     *
     * @param string $value
     * @return string
     */
    private static function cbor_bytes(string $value): string {
        return self::cbor_head(2, strlen($value)) . $value;
    }

    /**
     * Encodes a CBOR text string.
     *
     * @param string $value
     * @return string
     */
    private static function cbor_text(string $value): string {
        return self::cbor_head(3, strlen($value)) . $value;
    }

    /**
     * Encodes a CBOR item head.
     *
     * @param int $major The major type.
     * @param int $length The argument.
     * @return string
     */
    private static function cbor_head(int $major, int $length): string {
        if ($length < 24) {
            return chr(($major << 5) | $length);
        }
        if ($length < 0x100) {
            return chr(($major << 5) | 24) . chr($length);
        }
        return chr(($major << 5) | 25) . pack('n', $length);
    }
}
