<?php

// The developers' Telegram alerts (MON2). They are always in Arabic.

return [
    'unknown_environment' => 'ENV غير محدد',
    'job_failed' => "⚠️ فشلت مهمة: :job\nالطابور: :queue\nالسبب: :reason\nلن يتكرر التنبيه لهذه المهمة قبل :minutes دقائق.",
    'queue_down' => "⛔ الطابور :queue بلا عامل منذ :minutes دقيقة\nالمهام تنتظر ولا تُنفّذ (البريد والصور وتحديث المتجر).",
    'queue_back' => '✅ رجع عامل الطابور :queue بعد توقف نحو :minutes دقيقة',
];
