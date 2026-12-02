<?php
declare(strict_types=1);

namespace Madar\PublicWeb;

final class Hub implements SitemapProvider
{
    public static function register(Registry $registry): void
    {
        $registry->register(new Feature('site', Access::Public, [
            new ContentType('hub', 'CollectionPage', false, true, true),
        ], PublicPath::LOCALES, [new Route('hub', '')], new self(), 'docs/seo-geo/FEATURE_TEMPLATE.md#bilingual-hubs'));
    }

    public function find(string $path): ?Page
    {
        $copy = match ($path) {
            '/ar/' => [
                'مدار الهدى',
                'مدار الهدى منصة إسلامية مجانية بلا إعلانات لقراءة القرآن والاستماع إليه، ومتابعة الأذكار ومواقيت الصلاة.',
                [
                    'يمكنك قراءة القرآن والاستماع إلى التلاوات من المتصفح، أو استخدام تطبيق أندرويد للوصول إلى المصحف والأذكار والأدعية.',
                    'تضم المنصة أيضًا مواقيت الصلاة واتجاه القبلة ومكتبة للمقالات والدروس وقصص الأنبياء.',
                ],
            ],
            '/en/' => [
                'Madar Al-Huda',
                'Madar Al-Huda is a free, ad-free Islamic platform for reading and listening to the Quran, finding adhkar, and checking prayer times.',
                [
                    'Read the Quran and listen to recitations in your browser, or use the Android app to access the Mushaf, daily remembrance, and supplications.',
                    'The platform also provides prayer times, Qibla direction, and a library of articles, lessons, and stories of the prophets.',
                ],
            ],
            default => null,
        };
        if ($copy === null) {
            return null;
        }

        return new Page('madar-hub', 'hub', $path, Access::Public, Publication::Published, true, true,
            $copy[0], $copy[1], $copy[2], translations: ['ar' => '/ar/', 'en' => '/en/']);
    }

    public function sitemapPartitions(): iterable
    {
        yield 'pages';
    }

    public function sitemapPaths(string $partition): iterable
    {
        if ($partition === 'pages') {
            yield '/ar/';
            yield '/en/';
        }
    }
}
