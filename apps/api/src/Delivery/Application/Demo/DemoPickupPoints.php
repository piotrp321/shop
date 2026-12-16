<?php

declare(strict_types=1);

namespace App\Delivery\Application\Demo;

/**
 * The demonstration pickup points (docs/features/checkout-delivery/spec.md, D6, D10): about 2000 points in Polish
 * cities, the bigger the city the more points, with codes, streets, postal codes of the city and opening hours.
 * Deterministic: the same list on every run (ids derived from the codes), without a random generator.
 */
final class DemoPickupPoints
{
    /** City, its code, its first postal codes (NN-) and its points. */
    private const array CITIES = [
        ['Warszawa', 'WAW', ['00', '01', '02', '03', '04'], 260],
        ['Kraków', 'KRA', ['30', '31'], 150],
        ['Łódź', 'LOD', ['90', '91', '92', '93', '94'], 120],
        ['Wrocław', 'WRO', ['50', '51', '52', '53', '54'], 130],
        ['Poznań', 'POZ', ['60', '61'], 110],
        ['Gdańsk', 'GDA', ['80'], 100],
        ['Szczecin', 'SZC', ['70', '71'], 80],
        ['Bydgoszcz', 'BYD', ['85'], 70],
        ['Lublin', 'LUB', ['20'], 70],
        ['Białystok', 'BIA', ['15'], 60],
        ['Katowice', 'KAT', ['40'], 60],
        ['Gdynia', 'GDY', ['81'], 50],
        ['Częstochowa', 'CZE', ['42'], 45],
        ['Radom', 'RAD', ['26'], 40],
        ['Rzeszów', 'RZE', ['35'], 45],
        ['Toruń', 'TOR', ['87'], 40],
        ['Sosnowiec', 'SOS', ['41'], 35],
        ['Kielce', 'KIE', ['25'], 40],
        ['Gliwice', 'GLI', ['44'], 35],
        ['Olsztyn', 'OLS', ['10'], 40],
        ['Zabrze', 'ZAB', ['41'], 30],
        ['Bielsko-Biała', 'BIE', ['43'], 35],
        ['Bytom', 'BYT', ['41'], 25],
        ['Zielona Góra', 'ZIE', ['65'], 30],
        ['Rybnik', 'RYB', ['44'], 25],
        ['Ruda Śląska', 'RUD', ['41'], 20],
        ['Opole', 'OPO', ['45'], 30],
        ['Tychy', 'TYC', ['43'], 20],
        ['Gorzów Wielkopolski', 'GOR', ['66'], 25],
        ['Elbląg', 'ELB', ['82'], 20],
        ['Płock', 'PLO', ['09'], 25],
        ['Wałbrzych', 'WAL', ['58'], 20],
        ['Włocławek', 'WLO', ['87'], 20],
        ['Tarnów', 'TAR', ['33'], 20],
        ['Chorzów', 'CHO', ['41'], 15],
        ['Koszalin', 'KOS', ['75'], 20],
        ['Kalisz', 'KAL', ['62'], 20],
        ['Legnica', 'LEG', ['59'], 20],
        ['Grudziądz', 'GRU', ['86'], 15],
        ['Słupsk', 'SLU', ['76'], 15],
        ['Jaworzno', 'JAW', ['43'], 10],
        ['Jastrzębie-Zdrój', 'JAS', ['44'], 10],
        ['Nowy Sącz', 'NOW', ['33'], 15],
        ['Jelenia Góra', 'JEL', ['58'], 15],
        ['Siedlce', 'SIE', ['08'], 10],
        ['Mysłowice', 'MYS', ['41'], 10],
        ['Konin', 'KON', ['62'], 10],
        ['Piotrków Trybunalski', 'PIO', ['97'], 10],
        ['Inowrocław', 'INO', ['88'], 10],
        ['Zakopane', 'ZAK', ['34'], 5],
    ];

    private const array STREETS = [
        'ul. Mickiewicza', 'ul. Słowackiego', 'ul. Kościuszki', 'ul. Piłsudskiego', 'ul. Sienkiewicza', 'ul. Kopernika',
        'ul. Wojska Polskiego', 'ul. Ogrodowa', 'ul. Lipowa', 'ul. Polna', 'ul. Leśna', 'ul. Słoneczna', 'ul. Krótka',
        'ul. Szkolna', 'ul. Długa', 'ul. Żeromskiego', 'ul. Kolejowa', 'ul. Parkowa', 'ul. Kwiatowa', 'ul. Grunwaldzka',
        'al. Niepodległości', 'ul. 3 Maja', 'ul. Jana Pawła II', 'ul. Wolności', 'ul. Kasprowicza', 'ul. Reymonta',
    ];

    private const array PLACES = ['Automat paczkowy', 'Punkt w sklepie spożywczym', 'Punkt w kiosku', 'Automat paczkowy przy stacji paliw', 'Punkt w drogerii'];

    private const array HOURS = ['całodobowo', 'pn.–pt. 8:00–20:00, sob. 9:00–15:00', 'pn.–sob. 7:00–22:00', 'pn.–nd. 6:00–23:00'];

    /**
     * @return list<DemoPickupPoint>
     */
    public static function all(): array
    {
        $points = [];
        $streets = \count(self::STREETS);
        foreach (self::CITIES as $c => [$city, $cityCode, $prefixes, $count]) {
            for ($i = 1; $i <= $count; ++$i) {
                $n = $c * 1000 + $i;
                $code = \sprintf('%s%03d', $cityCode, $i);
                $place = self::PLACES[$n % \count(self::PLACES)];
                $points[] = new DemoPickupPoint(
                    self::id($code),
                    $code,
                    \sprintf('%s %s', $place, $code),
                    \sprintf('%s %d', self::STREETS[($n * 7) % $streets], 1 + ($n * 13) % 120),
                    \sprintf('%s-%03d', $prefixes[$i % \count($prefixes)], ($n * 37) % 1000),
                    $city,
                    str_starts_with($place, 'Automat') ? self::HOURS[0] : self::HOURS[1 + $n % 3],
                );
            }
        }

        return $points;
    }

    /**
     * A UUID (v8 layout) derived from the code, so the ids are the same on every run.
     */
    private static function id(string $code): string
    {
        $hex = md5('delivery-pickup-point:'.$code);

        return \sprintf('%s-%s-8%s-%x%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 13, 3), 8 | (hexdec($hex[16]) & 3), substr($hex, 17, 3), substr($hex, 20, 12));
    }
}
