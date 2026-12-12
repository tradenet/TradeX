<!DOCTYPE html>
<html>
  <head>
    <title>TradeX - <?php echo preg_replace('~^www\.~i', '', $_SERVER['HTTP_HOST']); ?></title>
    <meta http-equiv="X-UA-Compatible" content="IE=8" />
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
    <meta name="csrf-token" content="<?php echo h(cp_csrf_token()); ?>" />
    <link rel="stylesheet" type="text/css" href="css/style.css?v=<?php echo time(); ?>" />
    <script type="text/javascript" src="js/jquery.js?v=<?php echo time(); ?>"></script>
    <script type="text/javascript" src="js/csrf.js?v=<?php echo time(); ?>"></script>
    <script type="text/javascript" src="js/jquery-unload-fix.js?v=<?php echo time(); ?>"></script>
    <script type="text/javascript" src="js/jquery.ui.js?v=<?php echo time(); ?>"></script>
    <script type="text/javascript" src="js/cp.js?v=<?php echo time(); ?>"></script>
    <script type="text/javascript" src="js/chart.js?v=<?php echo time(); ?>"></script>
    <script type="text/javascript" src="js/chart-helper.js?v=<?php echo time(); ?>"></script>
    <script src="js/ruffle.js?v=<?php echo time(); ?>"></script>
  </head>
  <body>