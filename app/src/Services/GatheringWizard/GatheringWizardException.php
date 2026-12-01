<?php
declare(strict_types=1);

namespace App\Services\GatheringWizard;

use RuntimeException;

/**
 * Carries wizard errors mapped to steps and rows so the form can be re-rendered.
 */
class GatheringWizardException extends RuntimeException
{
    /**
     * @param list<array{step: int, row: string|null, field: string|null, message: string}> $errors
     */
    public function __construct(private array $errors)
    {
        parent::__construct($errors[0]['message'] ?? 'The gathering could not be saved.');
    }

    /**
     * Build an exception for one error.
     *
     * @param int $step Wizard step (see GatheringWizardService::STEP_*).
     * @param string $message User-facing message.
     * @param string|null $row Row key within the step.
     * @param string|null $field Field within the row or gathering.
     * @return self
     */
    public static function at(int $step, string $message, ?string $row = null, ?string $field = null): self
    {
        return new self([['step' => $step, 'row' => $row, 'field' => $field, 'message' => $message]]);
    }

    /**
     * @return list<array{step: int, row: string|null, field: string|null, message: string}>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }
}
