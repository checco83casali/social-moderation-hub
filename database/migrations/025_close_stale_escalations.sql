-- Righe di log rimaste `pending_human` dopo che il commento è stato risolto (decisione umana o
-- rianalisi scritte su una riga più recente): si chiudono con l'esito attuale del commento.
-- Dalla v2.7.3 il codice le chiude da solo; questa pulisce quelle già esistenti.
-- Si toccano solo commenti già risolti (approvati o nascosti), mai quelli ancora in coda.
UPDATE `moderation_log` l
JOIN `comments` c ON c.`id` = l.`comment_id`
SET l.`final_action` = CASE
        WHEN c.`status` IN ('hidden', 'hidden_reportable', 'removed', 'reported_legal') THEN 'hidden'
        ELSE 'approved'
    END
WHERE l.`final_action` = 'pending_human'
  AND c.`status` IN ('approved', 'hidden', 'hidden_reportable', 'removed', 'reported_legal');
