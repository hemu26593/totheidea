<?php

declare(strict_types=1);

namespace App\Domain\Visitors;

/**
 * The three normalised keys that decide whether two assessments are the same
 * business (ADR-020).
 *
 * ONE RULE, ONE IMPLEMENTATION. "The same company", "the same email" and "the
 * same phone" are decided here and nowhere else. The public form writes these
 * keys with the row, the migration backfilled them with the same code, and
 * RepeatAssessmentResolver matches on them - so a lead that counts as a repeat
 * on one screen counts as one everywhere.
 *
 * WHAT NORMALISATION IS, AND WHERE IT STOPS. Taking out the formatting people
 * vary without meaning anything by it: case, spacing, punctuation, a country
 * code. It stops well short of guessing that two different strings are the
 * same business, because every step past that point MERGES TWO LEADS, and a
 * wrong merge hides a real enquiry.
 *
 * SPECIFICALLY NOT DONE, and why:
 *
 *   - LEGAL SUFFIXES ARE KEPT. "Acme Pvt Ltd" and "Acme LLP" stay different,
 *     because they are frequently two real companies with one promoter, and
 *     collapsing them would file one business's answers under the other.
 *   - GMAIL DOT AND PLUS TRICKS ARE NOT UNDONE. "a.b@gmail.com" and
 *     "ab@gmail.com" are one inbox at one provider and two addresses
 *     everywhere else; the rule is provider-specific, so applying it
 *     generally would be wrong more often than right.
 *   - NOTHING IS TRANSLITERATED OR SOUNDEX-MATCHED. "Shree" and "Shri" are
 *     not made equal. A near-match is exactly what the possible-repeat review
 *     is for: a person decides, and the decision is recorded separately.
 *
 * A key is NEVER an identity on its own. Company alone matches two employees
 * of the same firm; email alone matches a shared office address. Both rules
 * that use these keys are compound, and the weaker of the two only ever
 * produces a question for a human.
 */
final readonly class VisitorIdentity
{
    private function __construct(
        public string $companyKey,
        public string $emailKey,
        public string $mobileKey,
    ) {}

    public static function of(string $companyName, string $email, string $mobile): self
    {
        return new self(
            companyKey: self::companyKey($companyName),
            emailKey: self::emailKey($email),
            mobileKey: self::mobileKey($mobile),
        );
    }

    public static function for(VisitorDetails $details): self
    {
        return self::of($details->companyName, $details->email, $details->mobile);
    }

    /**
     * Letters and digits only, lowercased.
     *
     * Punctuation and spacing are the whole of what people vary when typing
     * their own company name, and dropping both makes "Acme Pvt. Ltd." and
     * "ACME  Pvt Ltd" the same string without making any two different names
     * the same.
     */
    public static function companyKey(string $companyName): string
    {
        $lower = mb_strtolower(trim($companyName));

        return (string) preg_replace('/[^a-z0-9]+/u', '', $lower);
    }

    /**
     * Lowercased and trimmed, and nothing else.
     *
     * An address is compared as the visitor gave it. The local part of an
     * email is case-sensitive by the standard even though no real provider
     * treats it so, which is why this lowercases - and why it stops there.
     */
    public static function emailKey(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * Digits only, and then the last ten of them.
     *
     * Indian mobile numbers are ten digits; "+91", "0091" and a leading "0"
     * are dialling conventions rather than part of the number, and the same
     * person writes it all three ways. Taking the last ten digits makes those
     * one key. A shorter number is kept whole rather than padded, because a
     * landline or a malformed entry should fail to match rather than match
     * something it merely resembles.
     */
    public static function mobileKey(string $mobile): string
    {
        $digits = (string) preg_replace('/\D+/', '', $mobile);

        return strlen($digits) > 10 ? substr($digits, -10) : $digits;
    }

    /**
     * The keys as the visitor_assessments columns hold them.
     *
     * @return array<string, string>
     */
    public function toAttributes(): array
    {
        return [
            'company_key' => $this->companyKey,
            'email_key' => $this->emailKey,
            'mobile_key' => $this->mobileKey,
        ];
    }

    /**
     * Whether there is enough here to match on at all.
     *
     * A blank key matches every other blank key, which would make every
     * incomplete lead a repeat of every other one. The resolver asks this
     * before it looks anything up.
     */
    public function canMatchOnEmail(): bool
    {
        return $this->companyKey !== '' && $this->emailKey !== '';
    }

    public function canMatchOnMobile(): bool
    {
        return $this->companyKey !== '' && $this->mobileKey !== '';
    }
}
