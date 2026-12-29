<?php
declare(strict_types=1);

use Webauthn\{
    AuthenticatorAssertionResponseValidator, AuthenticatorAttestationResponseValidator,
    AuthenticatorSelectionCriteria, CredentialRecord, PublicKeyCredential,
    PublicKeyCredentialCreationOptions, PublicKeyCredentialRequestOptions,
    PublicKeyCredentialDescriptor, PublicKeyCredentialParameters,
    PublicKeyCredentialRpEntity, PublicKeyCredentialUserEntity
};
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Symfony\Component\Serializer\SerializerInterface;

final class RoundcubePasskeys
{
    private const SLOT = 'roundcube_webauthn';
    private string $host;
    private string $enrollment;
    private int $user;
    private $db;
    private string $table;
    private string $challenges;

    public function __construct(private string $origin, string $secret)
    {
        $app = rcmail::get_instance();
        $this->user = (int) $app->user->ID;
        if (!$this->user || !$secret || !preg_match('~^https://[a-z0-9.-]+$~D', $origin)) {
            throw new RuntimeException('Invalid WebAuthn context');
        }
        $this->host = substr($origin, 8);
        // Bind keys to this enrollment even across a rollback and TOTP reset.
        $this->enrollment = hash_hmac('sha256', $origin . "\0" . $this->user . "\0" . $secret,
            $app->config->get('des_key'));
        $this->db = $app->get_dbh();
        $this->table = $this->db->table_name('mcpcube_passkeys', true);
        $this->challenges = $this->db->table_name('mcpcube_challenges', true);
    }

    private function query(string $sql, ...$args)
    {
        $result = $this->db->query($sql, ...$args);
        if (!$result || $this->db->is_error($result)) {
            throw new RuntimeException('Passkey storage unavailable');
        }
        return $result;
    }

    public function keys(): array
    {
        $result = $this->query("SELECT * FROM {$this->table} WHERE user_id=? AND enrollment=? ORDER BY created_at",
            $this->user, $this->enrollment);
        $rows = [];
        while ($row = $this->db->fetch_assoc($result)) {
            $rows[$row['credential_hash']] = $row;
        }
        return $rows;
    }

    public function edit(string $hash, ?string $label): void
    {
        $where = " WHERE user_id=? AND enrollment=? AND credential_hash=?";
        $args = [$this->user, $this->enrollment, $hash];
        if ($label === null) {
            $this->query("DELETE FROM {$this->table}" . $where, ...$args);
        } else {
            $this->query("UPDATE {$this->table} SET label=?, revision=revision+1" . $where, $label, ...$args);
        }
        $this->changed();
    }

    private function changed(): void
    {
        if ($this->db->affected_rows() !== 1) {
            throw new RuntimeException('Stale operation');
        }
    }

    public function clear(): void
    {
        $this->query("DELETE FROM {$this->table} WHERE user_id=?", $this->user);
        unset($_SESSION[self::SLOT]);
    }

    public static function serializer(): SerializerInterface
    {
        require_once __DIR__ . '/vendor/autoload.php';
        return (new WebauthnSerializerFactory(AttestationStatementSupportManager::create()))->create();
    }

    private function options(bool $create, string $challenge, array $rows, SerializerInterface $serializer)
    {
        $ids = [];
        foreach ($rows as $row) {
            $record = $serializer->deserialize($row['record_json'], CredentialRecord::class, 'json');
            $ids[] = PublicKeyCredentialDescriptor::create('public-key', $record->publicKeyCredentialId);
        }
        if (!$create) {
            if (!$ids) {
                throw new RuntimeException('No passkeys');
            }
            return PublicKeyCredentialRequestOptions::create($challenge, $this->host, $ids, 'required', 120000);
        }
        if (count($ids) >= 20) {
            throw new RuntimeException('Passkey limit reached');
        }
        $name = rcmail::get_instance()->user->get_username();
        return PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create($this->host, $this->host),
            PublicKeyCredentialUserEntity::create($name, hex2bin($this->enrollment), $name),
            $challenge, [PublicKeyCredentialParameters::createPk(-7), PublicKeyCredentialParameters::createPk(-257)],
            AuthenticatorSelectionCriteria::create(null, 'required', 'preferred'), 'none', $ids, 120000
        );
    }

    public function begin(string $purpose): array
    {
        $serializer = self::serializer();
        $challenge = random_bytes(32);
        $options = $this->options($purpose === 'register', $challenge, $this->keys(), $serializer);
        $expires = time() + 120;
        $this->query("DELETE FROM {$this->challenges} WHERE expires <= ?", time());
        $this->query("INSERT INTO {$this->challenges} (challenge_hash,expires) VALUES (?,?)",
            hash('sha256', $challenge), $expires);
        $_SESSION[self::SLOT] = [$this->enrollment, $purpose, base64_encode($challenge), $expires];
        return json_decode($serializer->serialize($options, 'json', ['skip_null_values'=>true]), true, 32, JSON_THROW_ON_ERROR);
    }

    public function finish(string $purpose, string $json, string $label): void
    {
        $state = $_SESSION[self::SLOT] ?? [];
        unset($_SESSION[self::SLOT]);
        if (($state[0] ?? null) !== $this->enrollment || $state[1] !== $purpose
            || $state[3] <= time() || strlen($json) > 65536) {
            throw new RuntimeException('Invalid challenge');
        }
        $challenge = base64_decode($state[2], true);
        // Consume once even when two PHP workers handle the same session concurrently.
        $this->query("DELETE FROM {$this->challenges} WHERE challenge_hash=? AND expires>?",
            hash('sha256', $challenge), time());
        $this->changed();
        $serializer = self::serializer();
        $create = $purpose === 'register';
        $rows = $this->keys();
        $options = $this->options($create, $challenge, $rows, $serializer);
        $credential = $serializer->deserialize($json, PublicKeyCredential::class, 'json');
        $factory = new CeremonyStepManagerFactory();
        $factory->setAllowedOrigins([$this->origin], false);
        $hash = hash('sha256', $credential->rawId);
        if ($create) {
            $validator = AuthenticatorAttestationResponseValidator::create($factory->creationCeremony());
            $record = $validator->check($credential->response, $options, $this->host);
            if (!hash_equals($record->publicKeyCredentialId, $credential->rawId)) {
                throw new RuntimeException('Credential mismatch');
            }
            $this->query("INSERT INTO {$this->table}
                (credential_hash,user_id,enrollment,label,record_json,created_at) VALUES (?,?,?,?,?,?)",
                $hash, $this->user, $this->enrollment, $label, $serializer->serialize($record, 'json'), time());
        } else {
            $row = $rows[$hash] ?? throw new RuntimeException('Unknown passkey');
            $record = $serializer->deserialize($row['record_json'], CredentialRecord::class, 'json');
            $validator = AuthenticatorAssertionResponseValidator::create($factory->requestCeremony());
            $updated = $validator->check($record, $credential->response, $options, $this->host, hex2bin($this->enrollment));
            $this->query("UPDATE {$this->table} SET record_json=?,last_used=?,revision=revision+1
                WHERE credential_hash=? AND user_id=? AND enrollment=? AND revision=?",
                $serializer->serialize($updated, 'json'), time(), $hash, $this->user, $this->enrollment, $row['revision']);
        }
        $this->changed();
    }
}
