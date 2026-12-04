<?php

declare(strict_types=1);

namespace App\Catalog\Application\Sitemap;

/**
 * The XML of the sitemap protocol (https://www.sitemaps.org/protocol.html): a `urlset` of addresses and a
 * `sitemapindex` of sitemaps, absolute addresses in the given order, text escaped.
 */
final class SitemapXml
{
    private const string HEAD = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
    private const string NAMESPACE = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    /**
     * @param iterable<array{loc: string, lastmod?: \DateTimeImmutable}> $entries
     */
    public static function urlSet(iterable $entries): string
    {
        $xml = self::HEAD.'<urlset xmlns="'.self::NAMESPACE.'">'."\n";
        foreach ($entries as $entry) {
            $xml .= '  <url><loc>'.self::escape($entry['loc']).'</loc>'
                .(isset($entry['lastmod']) ? '<lastmod>'.$entry['lastmod']->format(\DATE_ATOM).'</lastmod>' : '')
                .'</url>'."\n";
        }

        return $xml.'</urlset>'."\n";
    }

    /**
     * @param iterable<string> $locations
     */
    public static function index(iterable $locations): string
    {
        $xml = self::HEAD.'<sitemapindex xmlns="'.self::NAMESPACE.'">'."\n";
        foreach ($locations as $location) {
            $xml .= '  <sitemap><loc>'.self::escape($location).'</loc></sitemap>'."\n";
        }

        return $xml.'</sitemapindex>'."\n";
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, \ENT_QUOTES | \ENT_XML1 | \ENT_SUBSTITUTE, 'UTF-8');
    }
}
