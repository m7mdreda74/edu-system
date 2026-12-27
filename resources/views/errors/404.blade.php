@php
    // Keep the branded page Arabic even when the exception text is not.
    $exceptionMessage = trim((string) ($exception->getMessage() ?? ''));
    $message = preg_match('/\p{Arabic}/u', $exceptionMessage) === 1
        ? $exceptionMessage
        : 'عذراً، الصفحة التي تبحث عنها لم تعد موجودة أو تم نقلها.';
@endphp
@include('errors.branded', [
    'status' => 404,
    'title' => 'الصفحة غير موجودة',
    'message' => $message,
])
