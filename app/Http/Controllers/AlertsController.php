<?php

namespace App\Http\Controllers;

use App\Alerts\Email;
use App\Mail\TestMail;
use App\Models\Computer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Throwable;

/** What the signed-in person hears about by email. The address is always their own. */
final class AlertsController
{
    public function show(Request $request): JsonResponse
    {
        $person = $request->user();

        return response()->json(['data' => [
            'email' => $person->email,
            'emailProblem' => match (true) {
                ! Email::isSetUp() => 'not_set_up',
                $person->alert_email_failing_since !== null => 'failing',
                default => null,
            },
            'choices' => [
                'backupFailed' => $person->alert_backup_failed,
                'silent' => $person->alert_silent,
                'damaged' => $person->alert_damaged,
                'silentAfterDays' => $person->silent_after_days,
            ],
        ]]);
    }

    public function update(Request $request): Response
    {
        $choices = $request->validate([
            'backupFailed' => ['required', 'boolean:strict'],
            'silent' => ['required', 'boolean:strict'],
            'damaged' => ['required', 'boolean:strict'],
            'silentAfterDays' => ['required', 'integer:strict', Rule::in(Computer::SILENT_AFTER_DAYS)],
        ]);
        $request->user()->forceFill([
            'alert_backup_failed' => $choices['backupFailed'],
            'alert_silent' => $choices['silent'],
            'alert_damaged' => $choices['damaged'],
            'silent_after_days' => $choices['silentAfterDays'],
        ])->save();

        return response()->noContent();
    }

    public function test(Request $request, Email $email): Response
    {
        abort_unless(Email::isSetUp(), 503, 'This server has no mail settings.');
        try {
            Mail::to($request->user()->email)->send(new TestMail);
        } catch (Throwable $error) {
            report($error);
            abort(503, 'The email couldn’t be sent.');
        }
        $email->works($request->user());

        return response()->noContent();
    }
}
