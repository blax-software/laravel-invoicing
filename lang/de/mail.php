<?php

return [
    'subject' => 'Deine Rechnung :number von :seller',
    'body' => "Hallo :buyer,\n\nvielen Dank für deine Bestellung. Deine Rechnung :number (:total) findest du als PDF im Anhang.\n\nLiebe Grüße\n:seller",
    'subject_credit_note' => 'Deine Gutschrift :number von :seller',
    'body_credit_note' => "Hallo :buyer,\n\nwir haben deine Rechnung :corrects teilweise gutgeschrieben. Deine Gutschrift :number (:total) findest du als PDF im Anhang.\n\nLiebe Grüße\n:seller",
    'subject_storno' => 'Stornierung deiner Rechnung :corrects von :seller',
    'body_storno' => "Hallo :buyer,\n\nwir haben deine Rechnung :corrects storniert. Die Stornorechnung :number (:total) findest du als PDF im Anhang.\n\nLiebe Grüße\n:seller",
];
