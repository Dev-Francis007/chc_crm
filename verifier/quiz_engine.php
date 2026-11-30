<?php
function verifier_build_quiz(array $lead): array
{
    global $conn;

    $vertical = trim((string)($lead['vertical'] ?? ''));
    $questions = [];
    if ($vertical !== '' && isset($conn) && $conn instanceof mysqli) {
        $stmt = $conn->prepare('SELECT id, display_question, question_type, hidden_keyword FROM vertical_quiz_questions WHERE vertical = ? ORDER BY id');
        if (!$stmt) {
            error_log('[Verifier quiz] Unable to prepare fixed-question lookup: ' . $conn->error);
        } else {
            $stmt->bind_param('s', $vertical);
            if (!$stmt->execute()) {
                error_log('[Verifier quiz] Unable to load fixed questions: ' . $stmt->error);
            } else {
                $result = $stmt->get_result();
                $application_text = (string)($lead['application_text'] ?? '');
                $application_lines = preg_split('/\R/u', $application_text) ?: [];
                while ($row = $result->fetch_assoc()) {
                    $hidden_keyword = trim((string)($row['hidden_keyword'] ?? ''));
                    $expected_answer = '';
                    if ($hidden_keyword !== '' && strcasecmp($hidden_keyword, 'No Mapping Needed') !== 0) {
                        $keyword_pattern = preg_quote($hidden_keyword, '/');
                        foreach ($application_lines as $line) {
                            if (preg_match('/^\s*' . $keyword_pattern . '\s*(?::\-|:|-)\s*(.*?)\s*$/iu', $line, $matches)) {
                                $expected_answer = trim($matches[1]);
                                if ($expected_answer !== '') break;
                            }
                        }
                    }
                    if ($expected_answer === '') {
                        $expected_answer = '[Manual Review Required]';
                    }

                    $question_text = (string)$row['display_question'];
                    $questions[] = [
                        'key' => 'vertical_quiz_' . (int)$row['id'],
                        'question_text' => $question_text,
                        'question' => $question_text,
                        'type' => $row['question_type'] === 'yesno' ? 'yesno' : 'text',
                        'scored' => true,
                        'expected_answer' => $expected_answer
                    ];
                }
            }
            $stmt->close();
        }
    }

    $questions = array_merge($questions, [
        [
            'key' => 'compulsory_med_records_have',
            'question_text' => 'Do you have any medical records related to this matter?',
            'question' => 'Do you have any medical records related to this matter?',
            'type' => 'yesno_unscored',
            'scored' => false,
            'expected_answer' => ''
        ],
        [
            'key' => 'compulsory_med_records_provide',
            'question_text' => 'Would you be able to provide your medical records to the attorney if requested?',
            'question' => 'Would you be able to provide your medical records to the attorney if requested?',
            'type' => 'yesno_unscored',
            'scored' => false,
            'expected_answer' => ''
        ],
        [
            'key' => 'compulsory_anything_else',
            'question_text' => 'Is there anything else about your situation that you believe would be important for the attorney reviewing your file to know?',
            'question' => 'Is there anything else about your situation that you believe would be important for the attorney reviewing your file to know?',
            'type' => 'text',
            'scored' => false,
            'expected_answer' => '',
            'no_quickfill' => true
        ],
        [
            'key' => 'compulsory_coached',
            'question_text' => 'Did anyone assist, guide, or coach you in providing the information you submitted for this claim?',
            'question' => 'Did anyone assist, guide, or coach you in providing the information you submitted for this claim?',
            'type' => 'yesno_strict',
            'scored' => true,
            'expected_answer' => 'No'
        ],
        [
            'key' => 'compulsory_how_heard',
            'question_text' => 'How did you first hear about Consumer Healthcare Compliance or this claim?',
            'question' => 'How did you first hear about Consumer Healthcare Compliance or this claim?',
            'type' => 'text',
            'scored' => false,
            'expected_answer' => '',
            'no_quickfill' => true
        ],
        [
            'key' => 'compulsory_accurate_truthful',
            'question_text' => 'To the best of your knowledge, is all of the information you have provided accurate and truthful?',
            'question' => 'To the best of your knowledge, is all of the information you have provided accurate and truthful?',
            'type' => 'yesno_strict',
            'scored' => true,
            'expected_answer' => 'Yes'
        ],
        [
            'key' => 'compulsory_prior_attorney',
            'question_text' => 'Have you previously spoken with or retained an attorney regarding this matter?',
            'question' => 'Have you previously spoken with or retained an attorney regarding this matter?',
            'type' => 'yesno_strict',
            'scored' => true,
            'expected_answer' => 'No'
        ],
        [
            'key' => 'compulsory_felony',
            'question_text' => 'Have you ever been convicted of a felony?',
            'question' => 'Have you ever been convicted of a felony?',
            'type' => 'yesno_strict',
            'scored' => true,
            'expected_answer' => 'No'
        ],
    ]);

    return $questions;
}

function verifier_grade_quiz(array $questions, array $answers, array $extra_answers = []): array
{
    $score = 0;
    $total = 0;
    $escape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $full_report_lines = [
        '[STEP 1]',
        'Claim Behalf: ' . $escape($extra_answers['behalf'] ?? ''),
        'Best Phone: ' . $escape($extra_answers['bestPhone'] ?? ''),
        '',
        '[VERIFICATION QUESTIONS]'
    ];
    $failed = [];
    $failed_lines = [];
    $informational_lines = [];
    $failed_report_lines = [
        '[STEP 1]',
        'Claim Behalf: ' . $escape($extra_answers['behalf'] ?? ''),
        'Best Phone: ' . $escape($extra_answers['bestPhone'] ?? ''),
    ];

    foreach ($questions as $question) {
        $answer = $answers[$question['key'] ?? ''] ?? null;
        $selected = is_array($answer) ? trim((string)($answer['selected'] ?? '')) : '';
        $expected = trim((string)($question['expected_answer'] ?? ''));
        $is_scored = (bool)($question['scored'] ?? ($expected !== ''));
        $is_correct = true;

        if ($is_scored) {
            $total++;
            if (strtolower($selected) === strtolower($expected)) {
                $score++;
            } else {
                $is_correct = false;
            }
        }

        $question_text = (string)($question['question'] ?? $question['question_text'] ?? '');
        $escapedQuestion = $escape($question_text);
        $escapedAnswer = $escape($selected);
        if ($is_scored && $is_correct) {
            $full_report_lines[] = $escapedQuestion . '<br>Answer: ' . $escapedAnswer
                . '<br><span style="color: #10b981; font-weight: bold;">Correct / Matched</span>';
        } elseif ($is_scored) {
            $full_report_lines[] = $escapedQuestion . '<br>Answer: ' . $escapedAnswer
                . '<br><span style="color: #ef4444; font-weight: bold;">Criteria not matched</span>';
            $failed_lines[] = $escapedQuestion . '<br>Answer: ' . $escapedAnswer
                . '<br><span style="color: #ef4444; font-weight: bold;">Criteria not matched</span>';
            $failed[] = [
                'question' => $question_text,
            ];
        } else {
            $full_report_lines[] = $escapedQuestion . '<br><span style="color: #38bdf8; font-weight: bold;">Recorded: '
                . $escapedAnswer . '</span>';
            if (in_array($question['key'] ?? '', [
                'compulsory_med_records_have',
                'compulsory_med_records_provide',
                'compulsory_anything_else',
                'compulsory_how_heard',
            ], true)) {
                $informational_lines[] = $escapedQuestion . '<br><span style="color: #38bdf8; font-weight: bold;">Recorded: '
                    . $escapedAnswer . '</span>';
            }
        }
    }

    if ($failed) {
        $failed_report_lines[] = '';
        $failed_report_lines[] = '[VERIFICATION QUESTIONS]';
        $failed_report_lines = array_merge($failed_report_lines, $failed_lines);
    } else {
        $failed_report_lines[] = '';
        $failed_report_lines[] = '[VERIFICATION QUESTIONS]';
        $failed_report_lines[] = '<span style="color: #10b981; font-weight: bold;">All criteria matched successfully.</span>';
    }
    $failed_report_lines = array_merge(
        array_slice($failed_report_lines, 0, 4),
        $informational_lines,
        array_slice($failed_report_lines, 4)
    );

    return [
        'score' => $score,
        'total' => $total,
        'report' => implode('<br><br>', $failed_report_lines),
        'full_report' => implode('<br><br>', $full_report_lines),
        'failed' => $failed
    ];
}
