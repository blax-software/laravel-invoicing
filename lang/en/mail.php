<?php

return [
    'subject' => 'Your invoice :number from :seller',
    'body' => "Hi :buyer,\n\nthank you for your order. Your invoice :number (:total) is attached as a PDF.\n\nBest regards\n:seller",
    'subject_credit_note' => 'Your credit note :number from :seller',
    'body_credit_note' => "Hi :buyer,\n\nwe have credited part of your invoice :corrects. Your credit note :number (:total) is attached as a PDF.\n\nBest regards\n:seller",
    'subject_storno' => 'Cancellation of your invoice :corrects from :seller',
    'body_storno' => "Hi :buyer,\n\nwe have cancelled your invoice :corrects. The cancellation invoice :number (:total) is attached as a PDF.\n\nBest regards\n:seller",
];
