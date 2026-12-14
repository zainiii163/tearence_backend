<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Your ebook</title>
</head>
<body style="font-family: Arial, sans-serif; color: #0f172a; line-height: 1.5; max-width: 640px; margin: 0 auto; padding: 24px;">
    <p>Hello{{ $buyerName ? ' ' . e($buyerName) : '' }},</p>
    <p>Thank you for your order. Your ebook is ready:</p>
    <p style="font-size: 18px; font-weight: bold; margin: 8px 0;">{{ $bookTitle }}</p>
    <p style="margin: 0 0 16px; color: #475569;">Sold by {{ $sellerName }} &middot; Order {{ $orderNumber }}</p>

    <p>
        <a href="{{ $downloadUrl }}" style="display: inline-block; background: #1e3a5f; color: #ffffff; padding: 12px 20px; border-radius: 8px; text-decoration: none; font-weight: bold;">Download your ebook (EPUB)</a>
    </p>

    <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 16px; margin: 16px 0; font-size: 14px;">
        <p style="margin: 0 0 8px;">This link works {{ $downloadLimit }} times{{ $expiresOn ? ' until ' . $expiresOn : '' }}.</p>
        <p style="margin: 0 0 8px;">Your copy is personal: your name and email are printed inside the book. Please do not share it.</p>
        <p style="margin: 0;">Open the EPUB file with Apple Books, Google Play Books, Kobo or any ebook reading app.</p>
    </div>

    <p style="color: #64748b; font-size: 13px;">If the link stops working, reply to this email with your order number.</p>
    <p>— Worldwide Adverts</p>
</body>
</html>
