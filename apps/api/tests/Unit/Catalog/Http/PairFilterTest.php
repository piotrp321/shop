<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Http;

use App\Catalog\UI\Http\PairFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

final class PairFilterTest extends TestCase
{
    public function testNoOptionIsValidAndEmpty(): void
    {
        $filter = PairFilter::options('category=x&page=2');

        self::assertSame([], $this->paths($filter));
        self::assertSame([], $filter->pairs());
    }

    public function testRepeatedKeyIsGroupedByAxisInTheOrderSent(): void
    {
        $filter = PairFilter::options('option='.rawurlencode('Kolor:czarne').'&q=a&option='.rawurlencode('Rozmiar:42').'&option='.rawurlencode('Kolor:biały').'&option='.rawurlencode('Kolor:czarne'));

        self::assertSame([], $this->paths($filter));
        self::assertSame(['Kolor' => ['czarne', 'biały'], 'Rozmiar' => ['42']], $filter->pairs());
    }

    public function testValueIsSplitOnTheFirstColonOnly(): void
    {
        $filter = PairFilter::options('option='.rawurlencode('Skala:1:50'));

        self::assertSame([], $this->paths($filter));
        self::assertSame(['Skala' => ['1:50']], $filter->pairs());
    }

    public function testPlusAndPercentEncodingAreDecoded(): void
    {
        $filter = PairFilter::options('option=Rozmiar+buta:42%20EU');

        self::assertSame(['Rozmiar buta' => ['42 EU']], $filter->pairs());
    }

    public function testLimitsAreInclusive(): void
    {
        $entries = ['option='.rawurlencode(str_repeat('o', 30).':'.str_repeat('w', 40))];
        for ($i = 1; $i < 50; ++$i) {
            $entries[] = 'option='.rawurlencode('Kolor:'.$i);
        }

        self::assertSame([], $this->paths(PairFilter::options(implode('&', $entries))));
        self::assertSame([], $this->paths(PairFilter::options(implode('&', array_map(static fn (int $i): string => 'option='.rawurlencode('Os'.$i.':x'), range(1, 5))))));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidQueryStrings(): iterable
    {
        yield 'no colon' => ['option=Kolor'];
        yield 'empty axis' => ['option=%3Aczarne'];
        yield 'empty value' => ['option=Kolor%3A'];
        yield 'empty entry' => ['option='];
        yield 'axis of 31 characters' => ['option='.str_repeat('o', 31).'%3Ax'];
        yield 'value of 41 characters' => ['option=Kolor%3A'.str_repeat('w', 41)];
        yield 'value with malformed UTF-8' => ['option=Kolor%3A%FF'];
        yield 'axis with malformed UTF-8' => ['option=%FF%3Ax'];
        yield 'bracket form' => ['option%5B%5D=Kolor%3Aczarne'];
        yield 'indexed bracket form' => ['option[0]=Kolor%3Aczarne'];
        yield '51 entries' => [implode('&', array_map(static fn (int $i): string => 'option=Kolor%3A'.$i, range(1, 51)))];
        yield 'six axes' => [implode('&', array_map(static fn (int $i): string => 'option=Os'.$i.'%3Ax', range(1, 6)))];
    }

    #[DataProvider('invalidQueryStrings')]
    public function testInvalidOptionIsReportedOnTheOptionPath(string $queryString): void
    {
        self::assertSame(['option'], array_unique($this->paths(PairFilter::options($queryString))));
    }

    public function testParametersHaveTheirOwnKeyAndLimits(): void
    {
        $filter = PairFilter::parameters('option='.rawurlencode('Kolor:czarne').'&parameter='.rawurlencode(str_repeat('n', 60).':'.str_repeat('w', 200)).'&parameter='.rawurlencode('Skala:1:50'));

        self::assertSame([], $this->paths($filter));
        self::assertSame([str_repeat('n', 60) => [str_repeat('w', 200)], 'Skala' => ['1:50']], $filter->pairs());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidParameters(): iterable
    {
        yield 'no colon' => ['parameter=Materia%C5%82', 'Parametr musi mieć postać nazwa:wartość.'];
        yield 'name of 61 characters' => ['parameter='.str_repeat('n', 61).'%3Ax', 'Nazwa parametru ma od 1 do 60 znaków, a wartość od 1 do 200.'];
        yield 'value of 201 characters' => ['parameter=n%3A'.str_repeat('w', 201), 'Nazwa parametru ma od 1 do 60 znaków, a wartość od 1 do 200.'];
        yield 'malformed UTF-8' => ['parameter=n%3A%FF', 'Parametr zawiera niedozwolone znaki.'];
        yield 'bracket form' => ['parameter%5B%5D=n%3Ax', 'Podaj parametry jako powtórzony klucz parameter, nie parameter[].'];
        yield '51 entries' => [implode('&', array_map(static fn (int $i): string => 'parameter=n%3A'.$i, range(1, 51))), 'Można podać najwyżej 50 parametrów.'];
        yield 'six names' => [implode('&', array_map(static fn (int $i): string => 'parameter=n'.$i.'%3Ax', range(1, 6))), 'Można podać parametry najwyżej 5 różnych nazw.'];
    }

    #[DataProvider('invalidParameters')]
    public function testInvalidParameterIsReportedOnTheParameterPathWithItsOwnMessage(string $queryString, string $message): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $violations = $validator->validate(PairFilter::parameters($queryString));

        self::assertCount(1, $violations);
        self::assertSame('parameter', $violations->get(0)->getPropertyPath());
        self::assertSame($message, $violations->get(0)->getMessage());
    }

    public function testViolationMessagesNeverContainTheSubmittedValue(): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        foreach ($validator->validate(PairFilter::options('option=SecretAxisWithoutColon')) as $violation) {
            self::assertStringNotContainsString('SecretAxis', (string) $violation->getMessage());
        }
    }

    public function testCollectingStopsOnceTheLimitIsExceeded(): void
    {
        $filter = PairFilter::options(implode('&', array_fill(0, 5000, 'option=Kolor%3Ax')));

        self::assertCount(51, $filter->entries());
    }

    /**
     * @return list<string>
     */
    private function paths(PairFilter $filter): array
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $paths = [];
        foreach ($validator->validate($filter) as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return $paths;
    }
}
