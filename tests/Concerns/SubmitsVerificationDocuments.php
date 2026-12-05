<?php

namespace Tests\Concerns;

use App\Support\AccountVerificationDocuments;
use Illuminate\Http\UploadedFile;

/**
 * Identity and Affiliation Verification: sign-up now requires the documents for the
 * account type. Tests about other sign-up rules post without them; this adds valid
 * documents for the submitted type unless the test sends its own.
 * (Document rules themselves are covered by AccountVerificationTest.)
 */
trait SubmitsVerificationDocuments
{
    public function post($uri, array $data = [], array $headers = [])
    {
        if ($uri === route('register.post') && ! array_key_exists('verification_id', $data)) {
            $data += self::verificationDocumentsFor(AccountVerificationDocuments::normalizeType($data['requestor_type'] ?? null));
        }
        // FIX-02-DEC: a contact number is required and students answer the representative
        // question; tests about other rules get valid defaults (the rules have their own tests).
        if ($uri === route('register.post')) {
            if (! array_key_exists('contact_number', $data)) {
                $data['contact_number'] = '09171234567';
            }
            if (($data['requestor_type'] ?? null) === 'student' && ! array_key_exists('org_representative', $data)) {
                $data['org_representative'] = 'no';
            }
        }

        return parent::post($uri, $data, $headers);
    }

    protected static function verificationDocumentsFor(string $type): array
    {
        $pdf = fn (string $name) => UploadedFile::fake()->create($name, 120, 'application/pdf');

        return match ($type) {
            'student' => [
                'school_id_number' => '23-' . random_int(1000, 9999) . '-' . random_int(100, 999),
                'verification_id_type' => 'pit_student_id', 'verification_id' => $pdf('id.pdf'),
                'verification_affiliation_type' => 'cor', 'verification_affiliation' => $pdf('cor.pdf'),
                'cor_academic_year' => AccountVerificationDocuments::academicYears()[0], 'cor_semester' => '1st Semester',
            ],
            'faculty', 'staff' => [
                'faculty_id' => $type === 'faculty' ? 'FAC-' . uniqid() : null,
                'verification_id_type' => 'pit_' . $type . '_id', 'verification_id' => $pdf('id.pdf'),
                'verification_affiliation_type' => 'coe', 'verification_affiliation' => $pdf('coe.pdf'),
                'affiliation_document_date' => now()->subMonth()->toDateString(),
            ],
            default => ['verification_id_type' => 'philsys', 'verification_id' => $pdf('id.pdf')],
        };
    }
}
