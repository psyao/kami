<?php

declare(strict_types=1);

namespace Psyao\Kami\Forms;

use Carbon\CarbonInterval;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Psyao\Kami\Forms\Internal\Forms;

/**
 * A front form a site declares under `kami.forms`: its handle, Laravel rules whose keys are its fields, and what becomes of a Submission (ADR 0015).
 * The site writes its own inputs inside `<x-kami::form>`; Kami renders no field.
 */
abstract class Form
{
    /** `ContactForm` → `contact`: the class name in snake_case, without a trailing `Form`. Used in the route, `form="…"` and `?sent=`. */
    public function handle(): string
    {
        return Str::snake(Str::replaceEnd('Form', '', class_basename(static::class)) ?: class_basename(static::class));
    }

    /**
     * Laravel validation rules; their keys are the fields, and only their validated values are stored. Field labels come from `validation.attributes`.
     *
     * @return array<string, mixed>
     */
    abstract public function rules(): array;

    /**
     * The Form's own Visitor checks, such as a captcha: Laravel rules validated with `rules()`, whose values are never stored nor sent back.
     * Their errors come under their own keys, whose first segment no key of `rules()` uses.
     *
     * @return array<string, mixed>
     */
    public function checks(): array
    {
        return [];
    }

    /**
     * The mail addresses a Submission is sent to.
     *
     * @return list<string>
     */
    public function recipients(): array
    {
        return [];
    }

    /** The field holding the visitor's mail address, put on `Reply-To`; `null` for none. */
    public function replyTo(): ?string
    {
        return null;
    }

    /**
     * What tells the site owner about a Submission: by default `SubmissionReceived`, a mail to `recipients()`. Each channel of its `via()`
     * is delivered and retried on its own; it is sent in the Admin language unless it sets its own `locale()`.
     */
    public function notification(Submission $submission): Notification
    {
        return new SubmissionReceived($this, $submission);
    }

    /** One line naming a Submission: by default its first text value in the order of `rules()`, truncated. */
    public function summary(Submission $submission): string
    {
        // In the order of `rules()`: MySQL's json column reorders an object's keys.
        $text = collect(Forms::fields($this))->map(fn (string $key): mixed => $submission->data[$key] ?? null)
            ->first(fn (mixed $value): bool => is_string($value) && trim($value) !== '');

        return Str::limit(Str::squish(is_string($text) ? $text : ''), 100);
    }

    /** How long a Submission is kept: twelve months by default, `null` forever. */
    public function retention(): ?CarbonInterval
    {
        return CarbonInterval::months(12);
    }

    /** `kami-forms.{handle}.label`, or the humanised handle. */
    final public function label(): string
    {
        $key = "kami-forms.{$this->handle()}.label";

        return Lang::has($key) ? (string) __($key) : Str::headline($this->handle());
    }

    /** The Confirmation a visitor reads once their Submission is accepted: `kami-forms.{handle}.confirmation`, or Kami's own. */
    final public function confirmation(): string
    {
        $key = "kami-forms.{$this->handle()}.confirmation";

        return (string) __(Lang::has($key) ? $key : 'kami::forms.confirmation');
    }

    /** Whether the current request is the page shown after this Form's Submission was accepted: `?sent={handle}`. */
    final public function sent(): bool
    {
        return request()->query('sent') === $this->handle();
    }
}
