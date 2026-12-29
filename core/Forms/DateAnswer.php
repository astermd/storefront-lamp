<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Forms;

/**
 * A `picker-date` answer in its two shapes: `YYYY-MM-DD` on file and on the
 * wire, `MM / DD / YYYY` in the box.
 *
 * **The journey stores the ISO date, and only the box shows the typed form.**
 * {@see AnswerSet} converts a posted date on the way in and
 * {@see FieldViewModel} converts it back on the way out, so every reader in
 * between -- the EMR submission, the lead, the rule evaluator -- sees one
 * unambiguous value, and a date that arrives from anywhere already in ISO form
 * renders the same way a typed one does.
 *
 * **Month first, and that is the one thing that must not be guessed.** The
 * field's placeholder says `MM / DD / YYYY` and `theme/js/datepicker.js` both
 * writes and parses that order, so `03/04` is the fourth of March. Read the
 * other way it is still a valid date, which is why this reads the same shape
 * the picker does rather than delegating to a permissive parser.
 *
 * **A date that does not exist answers null rather than the nearest one that
 * does.** A permissive parser rolls 31 February forward into March, turning a
 * typo into a plausible wrong date of birth on a clinical record. Null leaves
 * the answer exactly as the visitor gave it, where {@see AnswerValidator}
 * refuses it and the visitor can still see what they typed.
 */
final class DateAnswer
{
    /** The shape the field accepts, matching `theme/js/datepicker.js`. */
    private const string TYPED = '/^(\d{1,2})\s*\/\s*(\d{1,2})\s*\/\s*(\d{4})$/';

    /** What this converts to, and therefore also passes through untouched. */
    private const string ISO = '/^(\d{4})-(\d{2})-(\d{2})$/';

    /**
     * This answer as `YYYY-MM-DD`, or null when it is not a date this field
     * could have produced.
     *
     * Null is "leave it alone", not "reject it": validation is
     * {@see AnswerValidator}'s job, and a boundary that blanked an answer it
     * could not read would delete a clinician's only copy of it.
     */
    public static function iso(string $answer): ?string
    {
        $value = trim($answer);

        if (preg_match(self::ISO, $value, $iso) === 1) {
            return self::real((int) $iso[1], (int) $iso[2], (int) $iso[3]);
        }

        if (preg_match(self::TYPED, $value, $typed) !== 1) {
            return null;
        }

        return self::real((int) $typed[3], (int) $typed[1], (int) $typed[2]);
    }

    /**
     * This answer as the box shows it, `MM / DD / YYYY`, or the answer
     * untouched when it is not a date -- so a half-typed or mistyped value
     * goes back into the box exactly as the visitor left it.
     */
    public static function display(string $answer): string
    {
        $iso = self::iso($answer);
        if ($iso === null) {
            return $answer;
        }

        [$year, $month, $day] = explode('-', $iso);

        return sprintf('%s / %s / %s', $month, $day, $year);
    }

    /** The date, or null when those three numbers do not name one. */
    private static function real(int $year, int $month, int $day): ?string
    {
        if (!checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }
}
