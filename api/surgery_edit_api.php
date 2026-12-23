<?php
/**
 * 手术记录编辑兼容入口。
 * 统一复用风险监测 API，避免两套接口产生不同的监测状态和报告内容。
 */
$_GET['action'] = 'update_surgery_case';
require __DIR__ . '/risk_monitoring.php';
