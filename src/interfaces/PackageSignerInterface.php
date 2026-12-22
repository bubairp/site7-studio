<?php

namespace site7\studio\interfaces;

/**
 * Package signing. Ed25519PackageSigner is the registered implementation
 * (see docs/47_PACKAGE_SIGNING.md).
 */
interface PackageSignerInterface
{
    /** Whether this signer can actually produce/verify signatures. */
    public function isEnabled(): bool;

    /**
     * Signs a built .s7pkg and returns a signature string to persist
     * alongside the publication (or null if signing is disabled/unavailable).
     */
    public function sign(string $s7pkgPath): ?string;

    /**
     * Verifies a package's signature.
     */
    public function verify(string $s7pkgPath, ?string $signature): bool;
}
