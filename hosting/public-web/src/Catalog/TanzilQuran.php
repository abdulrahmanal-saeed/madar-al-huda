<?php
declare(strict_types=1);

namespace Madar\PublicWeb\Catalog;

use Madar\PublicWeb\SourceLink;

final class TanzilQuran
{
    private const TEXT_SHA256 = '6933e133dd56db778c801bf738848454e43648105a151e8d84d86a7cae39ec5f';
    private const METADATA_SHA256 = '8867c1d88191472adec9db694b3cd9f135b1a2ef580574d32cf888dcb22c5c7a';

    /** Load verbatim Arabic text from the same pinned inputs as the Android reader. @return iterable<CatalogEntry> */
    public static function entries(string $textFile, string $metadataFile): iterable
    {
        $text = self::verifiedFile($textFile, self::TEXT_SHA256);
        $metadata = simplexml_load_string(
            self::verifiedFile($metadataFile, self::METADATA_SHA256),
            \SimpleXMLElement::class,
            LIBXML_NONET,
        );
        if ($metadata === false || count($metadata->suras->sura) !== 114) {
            throw new \UnexpectedValueException('Invalid Tanzil metadata');
        }

        $marker = strpos($text, '# PLEASE DO NOT REMOVE OR CHANGE THIS COPYRIGHT BLOCK');
        if ($marker === false) {
            throw new \UnexpectedValueException('Missing Tanzil attribution notice');
        }
        $notice = preg_replace('/^# ?/m', '', substr($text, $marker));
        $sourceLink = SourceLink::fromHttps('Tanzil Project', 'https://tanzil.net/');
        $verses = self::readVerses(substr($text, 0, $marker));
        $basmala = $verses[1][0];
        // Two first rows in this edition add a shadda to the first letter.
        $basmalaVariants = [$basmala, str_replace('بِسْمِ', 'بِّسْمِ', $basmala)];

        foreach ($metadata->suras->sura as $sura) {
            $chapter = (int) $sura['index'];
            $name = (string) $sura['name'];
            if (!isset($verses[$chapter]) || count($verses[$chapter]) !== (int) $sura['ayas']) {
                throw new \UnexpectedValueException('Chapter does not match the pinned Tanzil metadata');
            }
            $opening = null;
            if ($chapter !== 1 && $chapter !== 9) {
                foreach ($basmalaVariants as $variant) {
                    if (str_starts_with($verses[$chapter][0], $variant . ' ')) {
                        $opening = $variant;
                        break;
                    }
                }
                if ($opening === null) {
                    throw new \UnexpectedValueException('Missing opening basmala in the pinned Tanzil text');
                }
            }
            yield new CatalogEntry(
                (string) $chapter,
                'ar',
                'سورة ' . $name,
                'النص العثماني لسورة ' . $name . ' من إصدار Tanzil الموثّق.',
                $verses[$chapter],
                [$notice],
                $sourceLink,
                numberedVerses: true,
                openingBasmala: $opening,
            );
        }
    }

    /** @return array<int, list<string>> */
    private static function readVerses(string $text): array
    {
        $chapters = [];
        $count = 0;
        foreach (preg_split('/\r\n|\n|\r/', $text) as $line) {
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (preg_match('/\A([1-9][0-9]{0,2})\|([1-9][0-9]{0,2})\|(.+)\z/u', $line, $parts) !== 1) {
                throw new \UnexpectedValueException('Invalid Tanzil verse row');
            }
            $chapter = (int) $parts[1];
            if ($chapter > 114 || (int) $parts[2] !== count($chapters[$chapter] ?? []) + 1) {
                throw new \UnexpectedValueException('Unexpected Tanzil verse position');
            }
            $chapters[$chapter][] = $parts[3];
            ++$count;
        }
        if (count($chapters) !== 114 || $count !== 6236) {
            throw new \UnexpectedValueException('Unexpected Tanzil chapter or verse count');
        }
        return $chapters;
    }

    private static function verifiedFile(string $path, string $digest): string
    {
        $content = is_file($path) ? file_get_contents($path, false, null, 0, 4 * 1024 * 1024) : false;
        if ($content === false || !hash_equals($digest, hash('sha256', $content))) {
            throw new \UnexpectedValueException('Tanzil input differs from the pinned release');
        }
        return $content;
    }
}
