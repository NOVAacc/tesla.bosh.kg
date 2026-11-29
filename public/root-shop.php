<?php
declare(strict_types=1);
$query=['page'=>'shop'];
if(is_string($_GET['edit']??null))$query['edit']=$_GET['edit'];
if(isset($_GET['saved']))$query['saved']='1';
header('Location: /root?'.http_build_query($query),true,($_SERVER['REQUEST_METHOD']??'GET')==='POST'?307:302);
exit;
