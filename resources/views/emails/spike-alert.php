<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>PBO early warning</title>
</head>
<body style="font-family: Arial, sans-serif; color: #222;">
    <p><?php echo htmlspecialchars($text); ?></p>

    <?php if (!empty($url)): ?>
        <p><a href="<?php echo htmlspecialchars($url); ?>">Open Reporting</a> (sign-in needed)</p>
    <?php endif; ?>

    <hr style="margin: 24px 0; border: none; border-top: 1px solid #ddd;">

    <p style="font-size: 12px; color: #666;">
        You're receiving this because you are on the early warning alert list.
        Ask the administrator to be removed from it.
    </p>
</body>
</html>
