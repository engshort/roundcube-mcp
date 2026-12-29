SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
    AND TABLE_NAME='mcpcube_passkeys' AND COLUMN_NAME IN
    ('credential_hash','user_id','enrollment','label','record_json','revision','created_at','last_used'))=8
  AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
    AND TABLE_NAME='mcpcube_challenges' AND COLUMN_NAME IN ('challenge_hash','expires'))=2
  AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
    AND ((TABLE_NAME='mcpcube_passkeys' AND COLUMN_NAME='credential_hash')
    OR (TABLE_NAME='mcpcube_challenges' AND COLUMN_NAME='challenge_hash')) AND COLUMN_KEY='PRI')=2,1,0);
