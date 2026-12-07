<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title><?php echo htmlspecialchars($name); ?></title>
</head>
<body style="font-family: Arial, sans-serif; color: #222;">
    <p>Attached is <strong><?php echo htmlspecialchars($name); ?></strong> for <?php echo htmlspecialchars($period); ?>.</p>
    <hr style="margin: 24px 0; border: none; border-top: 1px solid #ddd;">
    <p style="font-size: 12px; color: #666;">
        Sent automatically by <?php echo htmlspecialchars($organisation); ?>. Ask the administrator to be removed from this report.
    </p>
</body>
</html>
