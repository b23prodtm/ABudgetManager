<?php
declare(strict_types=1);

/**
 * CakePHP(tm) : Rapid Development Framework (https://cakephp.org)
 * Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @copyright Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 * @link      https://cakephp.org CakePHP(tm) Project
 * @since     0.2.9
 * @license   https://opensource.org/licenses/mit-license.php MIT License
 */
namespace App\Controller;

use Cake\Event\EventInterface;
use Cake\Controller\Controller;

/**
 * Application Controller
 *
 * Add your application-wide methods in the class below, your controllers
 * will inherit them.
 *
 * @link https://book.cakephp.org/5/en/controllers.html#the-app-controller
 */
class AppController extends Controller
{
    /**
     * Initialization hook method.
     *
     * Use this method to add common initialization code like loading components.
     *
     * e.g. `$this->loadComponent('FormProtection');`
     *
     * @return void
     */
    public function initialize(): void
    {
        parent::initialize();

        $this->loadComponent('Flash');
    }

    /**
     * Every route requires a logged-in user except those listed here.
     *
     * @return array<int, string>
     */
    protected function publicActions(): array
    {
        return [];
    }

    public function beforeFilter(EventInterface $event): void
    {
        // Budget/salary pages are private user data: never let a browser
        // or proxy cache them (shared-device leak). Static assets are not
        // served through controllers and keep their normal caching.
        $this->response = $this->response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Pragma', 'no-cache');
        $userId = $this->userId();
        $this->set('currentUserId', $userId);
        $this->set('currentUserEmail', $this->request->getSession()->read('Auth.email'));
        if ($userId === null && !in_array($this->request->getParam('action'), $this->publicActions(), true)) {
            $this->Flash->error('Veuillez vous connecter.');

            $event->setResult($this->redirect(['controller' => 'Users', 'action' => 'login']));
            $event->stopPropagation();
        }
    }

    protected function userId(): ?int
    {
        $id = $this->request->getSession()->read('Auth.id');

        return $id === null ? null : (int)$id;
    }
}
