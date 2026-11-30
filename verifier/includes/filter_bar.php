<?php
// Default to 'shift' if no filter is selected
$time_filter = $_GET['filter'] ?? 'shift';
$date_query = "";

switch ($time_filter) {
    case 'yesterday':
        $date_query = " AND DATE(l.created_at) = DATE(SUBDATE(NOW(), 1))";
        break;
    case '10days':
        $date_query = " AND l.created_at >= DATE_SUB(NOW(), INTERVAL 10 DAY)";
        break;
    case '30days':
        $date_query = " AND l.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
        break;
    case 'all':
        $date_query = ""; // No date restriction
        break;
    case 'shift':
    default:
        // Adjust '12 HOUR' to match your actual shift length
        $date_query = " AND l.created_at >= DATE_SUB(NOW(), INTERVAL 12 HOUR)";
        break;
}
?>

<div style="background: white; padding: 15px; border-radius: 8px; margin-bottom: 20px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); display: flex; align-items: center; gap: 15px;">
    <span style="font-size: 13px; font-weight: bold; color: #555;">Time Filter:</span>
    <div style="display: flex; gap: 8px;">
        <a href="?filter=shift" class="btn" style="padding: 5px 12px; font-size: 12px; background: <?php echo $time_filter=='shift' ? 'var(--primary-navy)' : '#e2e3e5'; ?>; color: <?php echo $time_filter=='shift' ? 'white' : '#333'; ?>; text-decoration: none; border-radius: 4px;">Today</a>
        
        <a href="?filter=yesterday" class="btn" style="padding: 5px 12px; font-size: 12px; background: <?php echo $time_filter=='yesterday' ? 'var(--primary-navy)' : '#e2e3e5'; ?>; color: <?php echo $time_filter=='yesterday' ? 'white' : '#333'; ?>; text-decoration: none; border-radius: 4px;">Yesterday</a>
        
        <a href="?filter=10days" class="btn" style="padding: 5px 12px; font-size: 12px; background: <?php echo $time_filter=='10days' ? 'var(--primary-navy)' : '#e2e3e5'; ?>; color: <?php echo $time_filter=='10days' ? 'white' : '#333'; ?>; text-decoration: none; border-radius: 4px;">Last 10 Days</a>
        
        <a href="?filter=30days" class="btn" style="padding: 5px 12px; font-size: 12px; background: <?php echo $time_filter=='30days' ? 'var(--primary-navy)' : '#e2e3e5'; ?>; color: <?php echo $time_filter=='30days' ? 'white' : '#333'; ?>; text-decoration: none; border-radius: 4px;">Last 30 Days</a>
        
        <a href="?filter=all" class="btn" style="padding: 5px 12px; font-size: 12px; background: <?php echo $time_filter=='all' ? 'var(--primary-navy)' : '#e2e3e5'; ?>; color: <?php echo $time_filter=='all' ? 'white' : '#333'; ?>; text-decoration: none; border-radius: 4px;">All Time</a>
    </div>
</div>