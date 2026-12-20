-- Stara verzija je bilješke knjiga spremala s htmlspecialchars() (ponekad dvaput),
-- pa se u bazi nalaze npr. "I&amp;#039;m". Sada se sprema čisti tekst, a escapea pri prikazu.
-- &amp; se dekodira prvi kako bi dvostruko kodirani zapisi postali jednostruki pa čisti.
UPDATE `book`
SET `note` = REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
             REPLACE(`note`, '&amp;', '&'),
             '&#039;', ''''), '&#39;', ''''), '&quot;', '"'), '&lt;', '<'), '&gt;', '>')
WHERE `note` REGEXP '&(amp|quot|lt|gt|#0?39);';

UPDATE `book`
SET `title` = REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
              REPLACE(`title`, '&amp;', '&'),
              '&#039;', ''''), '&#39;', ''''), '&quot;', '"'), '&lt;', '<'), '&gt;', '>')
WHERE `title` REGEXP '&(amp|quot|lt|gt|#0?39);';
