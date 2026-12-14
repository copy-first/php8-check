<?php
include 'db.php';
$total = '';
$res = mysql_query("SELECT * FROM orders WHERE client = '" . mysql_real_escape_string($_GET['client']) . "'");
while ($row = mysql_fetch_assoc($res)) {
    $total += $row['amount'];
    echo $row[title], ' ', $row['code']{0}, "<br>\n";
}
echo 'Total with delivery: ' . $total + 10;
echo implode($notes, ', ');
