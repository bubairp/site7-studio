<?php

namespace site7\studio\interfaces;

/**
 * Contract for a source of distributable .s7pkg packages. Implemented by
 * Commerce24MarketplaceRepository, which LibraryDistribution and
 * LibraryUpdater use to download the Theme and designs.
 */
interface MarketplaceRepositoryInterface
{
    /**
     * A short, unique identifier for this repository (e.g. 'commerce24').
     */
    public function getHandle(): string;

    /**
     * A human-readable label for this repository (e.g. "Commerce24 Repository").
     */
    public function getName(): string;

    /**
     * Resolves a package handle (and optional version) to a local filesystem
     * path for a .s7pkg file that PackageImportService can validate/import.
     *
     * @throws \Exception if the package (or that version of it) isn't available.
     */
    public function fetchPackage(string $handle, ?string $version = null): string;
}
