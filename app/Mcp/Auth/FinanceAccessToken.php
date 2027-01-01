<?php

declare(strict_types=1);

namespace App\Mcp\Auth;

use Carbon\CarbonImmutable;
use Laravel\Passport\Bridge\AccessToken;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Builder;
use League\OAuth2\Server\CryptKeyInterface;
use LogicException;
use Override;
use SensitiveParameter;

final class FinanceAccessToken extends AccessToken
{
    private CryptKeyInterface $signingKey;

    #[Override]
    public function setPrivateKey(#[SensitiveParameter] CryptKeyInterface $privateKey): void
    {
        $this->signingKey = $privateKey;
    }

    // Passport uses the first audience as the client ID. Bind the signed JWT
    // to this deployment and its single resource as well.
    #[Override]
    public function toString(): string
    {
        $key = $this->signingKey->getKeyContents();
        $subject = $this->getUserIdentifier();
        if ($key === '' || $subject === null || $subject === '') {
            throw new LogicException('A signing key and a user are required.');
        }
        $now = CarbonImmutable::now();
        $issuer = config('app.url');

        return Builder::new(new JoseEncoder(), ChainedFormatter::default())
            ->issuedBy($issuer)
            ->permittedFor($this->getClient()->getIdentifier(), $issuer . '/mcp')
            ->identifiedBy($this->getIdentifier())
            ->issuedAt($now)->canOnlyBeUsedAfter($now)->expiresAt($this->getExpiryDateTime())
            ->relatedTo($subject)
            ->withClaim('scopes', $this->getScopes())
            ->getToken(new Sha256(), InMemory::plainText($key))
            ->toString();
    }
}
