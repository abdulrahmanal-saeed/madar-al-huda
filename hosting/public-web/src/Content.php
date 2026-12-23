<?php
declare(strict_types=1);

namespace Madar\PublicWeb;

enum Access: string
{
    case Public = 'public';
    case Restricted = 'restricted';
    case Private = 'private';
}

enum Publication: string
{
    case Draft = 'draft';
    case Approved = 'approved';
    case Published = 'published';
    case Withdrawn = 'withdrawn';
    case Archived = 'archived';
}

interface ContentProvider
{
    /** Read the current public projection using the canonical, localized path. */
    public function find(string $path): ?Page;
}

final class SourceLink
{
    private function __construct(public readonly string $label, public readonly string $url)
    {
    }

    public static function fromHttps(string $label, mixed $url): ?self
    {
        if (preg_match('/[^\p{Z}\p{C}]/u', $label) !== 1 || !is_string($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($url);
        if (($parts['scheme'] ?? null) !== 'https' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        return new self($label, $url);
    }
}

final class Page
{
    /**
     * @param list<string> $paragraphs Visible plain-text content.
     * @param list<string> $sources Visible, verified references.
     * @param array<string, string> $translations Locale to canonical path.
     * @param list<string> $childPaths Canonical children of a catalog index.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $path,
        public readonly Access $access,
        public readonly Publication $publication,
        public readonly bool $approved,
        public readonly bool $licensedForWeb,
        public readonly string $title,
        public readonly string $description,
        public readonly array $paragraphs,
        public readonly array $sources = [],
        public readonly array $translations = [],
        public readonly bool $allowIndexing = true,
        public readonly ?\DateTimeImmutable $publishedAt = null,
        public readonly ?\DateTimeImmutable $modifiedAt = null,
        public readonly ?SourceLink $sourceLink = null,
        public readonly array $childPaths = [],
        public readonly bool $numberedVerses = false,
        public readonly ?string $openingBasmala = null,
        /** @var ?array{path: string, width: int, height: int} The picture shown when the page is shared. */
        public readonly ?array $image = null,
        /** @var list<array> Sections of a page made in the dashboard (Blocks). */
        public readonly array $blocks = [],
        /** The title search engines show, when it is not the page's own. */
        public readonly ?string $headTitle = null,
        /** @var array<string, mixed> More of the page's own structured data; every value is visible on the page or published elsewhere on the site. */
        public readonly array $facts = [],
    ) {
    }
}

final class ContentType
{
    public function __construct(
        public readonly string $id,
        public readonly string $schemaType,
        public readonly bool $requiresSources,
        public readonly bool $allowIndexing,
        public readonly bool $includeInSitemap,
    ) {
        if (!preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $id)
            || !preg_match('/\A[A-Z][A-Za-z0-9]{0,63}\z/', $schemaType)
            || ($includeInSitemap && !$allowIndexing)) {
            throw new \InvalidArgumentException('Invalid content type policy');
        }
    }
}
