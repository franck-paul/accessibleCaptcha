<?php

/**
 * @brief accessibleCaptcha, a plugin for Dotclear 2
 *
 * @package Dotclear
 * @subpackage Plugins
 *
 * @author Julien Wajsberg and contributors
 *
 * @copyright Julien Wajsberg
 * @copyright GPL-2.0 https://www.gnu.org/licenses/gpl-2.0.html
 */
declare(strict_types=1);

namespace Dotclear\Plugin\accessibleCaptcha;

use Dotclear\App;
use Dotclear\Database\MetaRecord;
use Dotclear\Database\Statement\DeleteStatement;
use Dotclear\Database\Statement\SelectStatement;
use Dotclear\Helper\Crypt;
use Dotclear\Helper\Network\Http;
use Exception;

class AccessibleCaptcha
{
    /**
     * @var string CAPTCHA_TABLE_NAME
     */
    public const CAPTCHA_TABLE_NAME = 'captcha';

    /**
     * @var string CAPTCHA_HASH_TABLE_NAME
     */
    public const CAPTCHA_HASH_TABLE_NAME = 'captcha_hash';

    private readonly string $table;

    private readonly string $table_hash;

    // ttl des hash en minutes
    private static int $hash_ttl_min = 60; // 1h

    public function __construct()
    {
        $this->table      = App::db()->con()->prefix() . self::CAPTCHA_TABLE_NAME;
        $this->table_hash = App::db()->con()->prefix() . self::CAPTCHA_HASH_TABLE_NAME;
    }

    /**
     * Gets the random question and hash.
     *
     * Ce hash fait l'association entre cette question et le formulaire, et sera supprimé
     * lorsque la question sera répondue.
     *
     * @param      string  $blog_id  The blog identifier
     *
     * @return     array{id: int, question: string, hash: string}   The random question and hash.
     */
    public function getRandomQuestionAndHash(string $blog_id): array
    {
        $question         = $this->getRandomQuestion($blog_id);
        $question['hash'] = $this->setAndReturnHashForQuestion($question['id']);

        return $question;
    }

    /**
     * Determines if answer is correct for the given hash.
     *
     * si la réponse est correcte, on supprime le hash
     * cette méthode supprime aussi les hash obsolètes
     *
     * @param      string  $hash    The hash
     * @param      string  $answer  The answer
     *
     * @return     bool    True if answer correct for hash, False otherwise.
     */
    public function isAnswerCorrectForHash(string $hash, string $answer): bool
    {
        if ($this->checkAnswer($hash, $answer)) {
            $this->removeHash($hash);

            return true;
        }

        return false;
    }

    /**
     * Gets the question for hash.
     *
     * @param      string  $hash   The hash
     *
     * @return     array{id: int, question: string, hash: string}   The question for hash.
     */
    public function getQuestionForHash(string $hash): array
    {
        $selectStatement = new SelectStatement();
        $selectStatement
            ->from([
                $selectStatement->as($this->table, 'C'),
                $selectStatement->as($this->table_hash, 'H'),
            ])
            ->columns([
                $selectStatement->as('C.id', 'id'),
                $selectStatement->as('C.question', 'question')])
            ->where('H.hash = ' . $selectStatement->quote($hash))
            ->and('H.captcha_id = C.id');

        $rs = $selectStatement->select() ?? MetaRecord::newFromArray([]);

        $id       = 0;
        $question = '';
        if ($rs->count() > 0) {
            $id       = $rs->intField('id');
            $question = $rs->strField('question');
        }

        return [
            'id'       => $id,
            'question' => $question,
            'hash'     => $hash,
        ];
    }

    /**
     * Gets the random question.
     * Cette méthode initialise une question pour ce blog s'il n'en existe pas encore
     *
     * @param      string  $blog_id  The blog identifier
     *
     * @return     array{id: int, question: string}   The random question.
     */
    private function getRandomQuestion(string $blog_id): array
    {
        $this->checkAndInitQuestions($blog_id);

        // On tire une question au hasard
        $rand = random_int(0, $this->getCountQuestions($blog_id) - 1);

        // On récupére son contenu
        return $this->getQuestionInOrder($blog_id, $rand);
    }

    /**
     * Gets the question in order.
     *
     * @param      string  $blog_id  The blog identifier
     * @param      int     $nb       The number of
     *
     * @return     array{id: int, question: string}   The question in order.
     */
    private function getQuestionInOrder(string $blog_id, int $nb): array
    {
        $selectStatement = new SelectStatement();
        $selectStatement
            ->columns([
                'id',
                'question',
            ])
            ->from($this->table)
            ->where('blog_id = ' . $selectStatement->quote($blog_id))
            ->order('id ASC')
            ->limit([$nb, 1])
        ;

        $rs = $selectStatement->select() ?? MetaRecord::newFromArray([]);

        $id       = 0;
        $question = '';
        if ($rs->count() > 0) {
            $id       = $rs->intField('id');
            $question = $rs->strField('question');
        }

        return [
            'id'       => $id,
            'question' => $question,
        ];
    }

    /**
     * Check if the answer is correct
     *
     * @param      string  $hash    The hash
     * @param      string  $answer  The answer
     */
    private function checkAnswer(string $hash, string $answer): bool
    {
        if ($hash === '' || $answer === '') {
            return false;
        }

        // Vérifions que la réponse est correcte
        $selectStatement = new SelectStatement();
        $selectStatement
            ->from([
                $selectStatement->as($this->table, 'C'),
                $selectStatement->as($this->table_hash, 'H'),
            ])
            ->column($selectStatement->count('C.id'))
            ->where('H.hash = ' . $selectStatement->quote($hash))
            ->and('H.captcha_id = C.id')
            ->and('C.answer = ' . $selectStatement->quote($answer))
        ;

        $rs = $selectStatement->select();
        if ($rs instanceof MetaRecord) {
            return $rs->cardinal() > 0;
        }

        return false;
    }

    /**
     * Removes a hash.
     *
     * @param      string  $hash   The hash
     */
    private function removeHash(string $hash): void
    {
        if ($hash === '') {
            return;
        }

        // On en profite pour enlever les anciens
        $expired_timestamp = gmmktime((int) gmdate('H'), (int) gmdate('i') - self::$hash_ttl_min);
        $expired_datetime  = gmdate('Y-m-d H:i:s', $expired_timestamp === false ? null : $expired_timestamp);

        $deleteStatement = new DeleteStatement();
        $deleteStatement
            ->from($this->table_hash)
            ->where('hash = ' . $deleteStatement->quote($hash))
            ->or('timestamp < ' . $deleteStatement->quote($expired_datetime))
            ->delete()
        ;

        App::blog()->triggerBlog();
    }

    /**
     * Sets and return hash for question.
     *
     * @param      int     $id     The new value
     */
    private function setAndReturnHashForQuestion(int $id): string
    {
        if ($id === 0) {
            return '';
        }

        App::db()->con()->writeLock($this->table_hash);

        try {
            // Get a new id
            $selectStatement = new SelectStatement();
            $selectStatement
                ->column($selectStatement->max('id'))
                ->from($this->table_hash)
            ;

            $rs     = $selectStatement->select();
            $new_id = $rs instanceof MetaRecord ? $rs->cardinal() : 0;
            $new_id++;

            $hash = $this->getHash();
            $cur  = App::db()->con()->openCursor($this->table_hash);
            $cur->setIntField('captcha_id', $id);
            $cur->setIntField('id', $new_id);
            $cur->setStrField('timestamp', gmdate('Y-m-d H:i:s'));
            $cur->setStrField('hash', $hash);

            $cur->insert();

            App::db()->con()->unlock();
        } catch (Exception $exception) {
            App::db()->con()->unlock();

            throw $exception;
        }

        return $hash;
    }

    /**
     * Gets the hash.
     *
     * @return     string  The hash.
     */
    private function getHash(): string
    {
        // on va supposer que c'est suffisamment random pour un captcha
        return Http::browserUID(Crypt::hmac(App::config()->masterKey(), Crypt::createPassword()));
    }

    /**
     * Gets the questions count.
     *
     * @param      string  $blog_id  The blog identifier
     *
     * @return     int     The count.
     */
    private function getCountQuestions(string $blog_id): int
    {
        $selectStatement = new SelectStatement();
        $selectStatement
            ->column($selectStatement->count('id'))
            ->from($this->table)
            ->where('blog_id = ' . $selectStatement->quote($blog_id))
        ;
        $rs = $selectStatement->select();

        return $rs instanceof MetaRecord ? $rs->cardinal() : 0;
    }

    /**
     * Check and init questions
     *
     * @param      string  $blog_id  The blog identifier
     */
    private function checkAndInitQuestions(string $blog_id): void
    {
        App::db()->con()->writeLock($this->table);

        try {
            $count = $this->getCountQuestions($blog_id);
            if ($count === 0) {
                $this->initQuestions($blog_id);
            }

            App::db()->con()->unlock();
        } catch (Exception $exception) {
            App::db()->con()->unlock();

            throw $exception;
        }
    }

    /**
     * Initializes the questions.
     *
     * @param      string  $blog_id  The blog identifier
     */
    public function initQuestions(string $blog_id): void
    {
        // On supprime tout
        $deleteStatement = new DeleteStatement();
        $deleteStatement
            ->from($this->table)
            ->where('blog_id = ' . $deleteStatement->quote($blog_id))
            ->delete()
        ;

        // Et on ajoute la question par défaut
        $this->addQuestion(
            $blog_id,
            __('What makes two plus two?'),
            '4'
        );
    }

    /**
     * Adds a question.
     *
     * @param      string  $blog_id   The blog identifier
     * @param      string  $question  The question
     * @param      string  $answer    The answer
     */
    public function addQuestion(string $blog_id, string $question, string $answer): void
    {
        // Get a new id
        $selectStatement = new SelectStatement();
        $selectStatement
            ->column($selectStatement->max('id'))
            ->from($this->table)
        ;

        $rs = $selectStatement->select();
        $id = $rs instanceof MetaRecord ? $rs->cardinal() : 0;
        $id++;

        // Insert the new question
        $cur = App::db()->con()->openCursor($this->table);
        $cur->setIntField('id', $id);
        $cur->setStrField('question', $question);
        $cur->setStrField('answer', $answer);
        $cur->setStrField('blog_id', $blog_id);
        $cur->insert();
    }

    /**
     * Gets all questions.
     *
     * @param      string  $blog_id  The blog identifier
     *
     * @return     array<array-key, array{id: int, question: string, answer: string}>   All questions.
     */
    public function getAllQuestions(string $blog_id): array
    {
        $selectStatement = new SelectStatement();
        $selectStatement
            ->columns([
                'id',
                'question',
                'answer',
            ])
            ->from($this->table)
            ->where('blog_id = ' . $selectStatement->quote($blog_id))
        ;

        $rs     = $selectStatement->select();
        $result = [];
        if ($rs instanceof MetaRecord) {
            while ($rs->fetch()) {
                $result[] = [
                    'id'       => $rs->intField('id'),
                    'question' => $rs->strField('question'),
                    'answer'   => $rs->strField('answer'),
                ];
            }
        }

        return $result;
    }

    /**
     * Removes questions.
     *
     * @param      string       $blog_id  The blog identifier
     * @param      array<int>   $arr_ids  The arr identifiers
     */
    public function removeQuestions(string $blog_id, array $arr_ids): void
    {
        $deleteStatement = new DeleteStatement();
        $deleteStatement
            ->from($this->table)
            ->where('blog_id = ' . $deleteStatement->quote($blog_id))
            ->and('id ' . $deleteStatement->in($arr_ids, 'int'))
            ->delete()
        ;
    }
}
