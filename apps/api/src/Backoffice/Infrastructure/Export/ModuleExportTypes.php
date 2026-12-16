<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Export;

use App\Backoffice\Application\Export\ExportFilterNotFound;
use App\Backoffice\Application\Export\ExportTypes;
use App\Backoffice\Application\Export\InvalidExportFilters;
use App\Shared\Infrastructure\Export\ExportFilterNotFound as SourceFilterNotFound;
use App\Shared\Infrastructure\Export\ExportSource;
use App\Shared\Infrastructure\Export\ShortLivedExportSource;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The export sources the modules register (ExportSource), by their type. The filters of a job are checked as the grid's
 * list checks them: only the names its query takes, only texts, then the constraints of the query and the source's own
 * check; a violation is reported under `filters.<name>`.
 */
final readonly class ModuleExportTypes implements ExportTypes
{
    /** The retention of a job of a type that does not set its own. */
    private const string RETENTION = '+1 year';

    /** @var array<string, ExportSource<object>> */
    private array $sources;

    /**
     * @param iterable<ExportSource<object>> $sources
     */
    public function __construct(
        #[AutowireIterator(ExportSource::TAG)]
        iterable $sources,
        private ValidatorInterface $validator,
    ) {
        $byType = [];
        foreach ($sources as $source) {
            $byType[$source->type()] = $source;
        }
        $this->sources = $byType;
    }

    public function types(): array
    {
        return array_keys($this->sources);
    }

    public function attribute(string $type): ?string
    {
        return ($this->sources[$type] ?? null)?->attribute();
    }

    public function fileName(string $type): string
    {
        return $this->source($type)->fileName();
    }

    public function retention(string $type): string
    {
        $source = $this->source($type);

        return $source instanceof ShortLivedExportSource ? $source->retention() : self::RETENTION;
    }

    public function check(string $type, array $filters): array
    {
        $source = $this->source($type);
        $filtersObject = $this->filters($source, $filters);
        try {
            $source->check($filtersObject);
        } catch (SourceFilterNotFound $exception) {
            throw new ExportFilterNotFound($exception->polishMessage, previous: $exception);
        }

        return $source->describe($filtersObject);
    }

    /**
     * @return ExportSource<object>
     */
    public function source(string $type): ExportSource
    {
        return $this->sources[$type] ?? throw new \InvalidArgumentException(\sprintf('No export source of the type "%s".', $type));
    }

    /**
     * The filters of a job as the source's query, from filters that were checked at the creation of the job.
     *
     * @param ExportSource<object>  $source
     * @param array<string, string> $filters
     */
    public function stored(ExportSource $source, array $filters): object
    {
        $class = $source->filtersClass();

        return new $class(...$filters);
    }

    /**
     * @param ExportSource<object> $source
     * @param array<mixed>         $filters
     */
    private function filters(ExportSource $source, array $filters): object
    {
        $class = $source->filtersClass();
        $known = [];
        foreach ((new \ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $known[$parameter->getName()] = true;
        }

        $violations = new ConstraintViolationList();
        foreach ($filters as $name => $value) {
            if (!\is_string($name) || !isset($known[$name])) {
                $violations->add($this->violation((string) $name, 'Nieznany filtr.', $value));
            } elseif (!\is_string($value)) {
                $violations->add($this->violation($name, 'Wartość filtra musi być tekstem.', $value));
            }
        }
        if (\count($violations) > 0) {
            throw new InvalidExportFilters($violations);
        }

        /** @var array<string, string> $filters */
        $object = new $class(...$filters);
        $found = $this->validator->validate($object);
        if (\count($found) > 0) {
            $prefixed = new ConstraintViolationList();
            foreach ($found as $violation) {
                $prefixed->add(new ConstraintViolation(
                    $violation->getMessage(),
                    $violation->getMessageTemplate(),
                    $violation->getParameters(),
                    $violation->getRoot(),
                    'filters.'.$violation->getPropertyPath(),
                    $violation->getInvalidValue(),
                    $violation->getPlural(),
                    $violation->getCode(),
                    $violation->getConstraint(),
                ));
            }

            throw new InvalidExportFilters($prefixed);
        }

        return $object;
    }

    private function violation(string $name, string $message, mixed $value): ConstraintViolation
    {
        return new ConstraintViolation($message, $message, [], null, 'filters.'.$name, $value);
    }
}
