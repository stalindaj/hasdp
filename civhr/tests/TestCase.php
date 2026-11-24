<?php

namespace Tests;

use App\Models\LeaveApplication;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * A leave is decided only once 7.B names a recommending officer. Tests
     * about something else fill one in first (leaving any typed one alone).
     */
    protected function withRecommender(LeaveApplication $leave): void
    {
        $leave = $leave->fresh();
        if (trim((string) ($leave->recommender_sig['name'] ?? '')) === '') {
            $leave->update(['recommender_sig' => [
                'rank' => 'MAJ', 'name' => 'TEST RECOMMENDER', 'branch' => 'PAF',
                'position' => '', 'designation' => '',
            ]]);
        }
    }
}
