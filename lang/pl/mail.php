<?php

return [
    'subject' => 'Twoja faktura :number od :seller',
    'body' => "Cześć :buyer,\n\ndziękujemy za Twoje zamówienie. Twoja faktura :number (:total) jest w załączniku jako PDF.\n\nPozdrawiamy\n:seller",
    'subject_credit_note' => 'Twoja faktura korygująca :number od :seller',
    'body_credit_note' => "Cześć :buyer,\n\nskorygowaliśmy część Twojej faktury :corrects. Faktura korygująca :number (:total) jest w załączniku jako PDF.\n\nPozdrawiamy\n:seller",
    'subject_storno' => 'Storno Twojej faktury :corrects od :seller',
    'body_storno' => "Cześć :buyer,\n\nanulowaliśmy Twoją fakturę :corrects. Storno :number (:total) jest w załączniku jako PDF.\n\nPozdrawiamy\n:seller",
];
