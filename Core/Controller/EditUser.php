<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2017-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

namespace FacturaScripts\Core\Controller;

use FacturaScripts\Core\KernelException;
use FacturaScripts\Core\Lib\ExtendedController\BaseView;
use FacturaScripts\Core\Lib\ExtendedController\EditController;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\Page;
use FacturaScripts\Dinamic\Model\RoleUser;
use FacturaScripts\Dinamic\Model\User;

/**
 * Controlador para editar un único elemento del modelo User
 *
 * @author Carlos García Gómez           <carlos@facturascripts.com>
 * @author Jose Antonio Cuello Principal <yopli2000@gmail.com>
 */
class EditUser extends EditController
{
    public function getImageUrl(): string
    {
        return $this->getModel()->gravatar();
    }

    public function getModelClassName(): string
    {
        return 'User';
    }

    public function getPageData(): array
    {
        $data = parent::getPageData();
        $data['menu'] = 'admin';
        $data['title'] = 'user';
        $data['icon'] = 'fa-solid fa-user-circle';
        return $data;
    }

    private function allowUpdate(): bool
    {
        // precargamos los datos del usuario
        $user = new User();
        $code = $this->request->queryOrInput('code');
        if (false === $user->load($code)) {
            // usuario no encontrado, puede ser un usuario nuevo, así que solo admin puede crearlo
            return $this->user->admin;
        }

        return $this->canUpdateUser($user);
    }

    private function canUpdateUser(User $user): bool
    {
        // admin puede actualizar todos los usuarios
        if ($this->user->admin) {
            return true;
        }

        // los usuarios no admin solo pueden actualizar sus propios datos
        return $user->exists() && $user->nick === $this->user->nick;
    }

    /**
     * Cierra las sesiones abiertas del usuario. Si es el propio usuario, mantiene la de este dispositivo.
     */
    protected function closeSessionsAction(): void
    {
        $user = new User();
        $code = $this->request->input('code', '');
        if (false === $this->requestTargetMatches($code)) {
            Tools::log()->warning('not-allowed-update');
            return;
        } elseif (false === $user->load($code)) {
            Tools::log()->error('record-not-found');
            return;
        } elseif (false === $this->canUpdateUser($user)) {
            Tools::log()->warning('not-allowed-update');
            return;
        } elseif (false === $this->validateFormToken()) {
            return;
        }

        $user->closeSessions();
        if (false === $user->save()) {
            Tools::log()->error('record-save-error');
            return;
        }

        // si es el propio usuario, renovamos la cookie de este dispositivo para mantener su sesión
        if ($user->nick === $this->user->nick) {
            $this->response->cookie('fsLogkey', $user->logkey);
            Tools::log()->notice('other-sessions-closed');
            return;
        }

        Tools::log()->notice('sessions-closed');
    }

    /**
     * Carga las vistas
     */
    protected function createViews()
    {
        parent::createViews();

        $this->setTabsPosition('top');

        // añadimos la pestaña de roles
        if ($this->user->admin) {
            $this->createViewsRole();
        }

        // añadimos la pestaña de opciones de página
        $this->createViewsPageOptions();

        // añadimos la pestaña de emails
        $this->createViewsEmails();
    }

    protected function createViewsEmails(string $viewName = 'ListEmailSent'): void
    {
        $this->addListView($viewName, 'EmailSent', 'emails-sent', 'fa-solid fa-envelope')
            ->addOrderBy(['date'], 'date', 2)
            ->addSearchFields(['addressee', 'body', 'subject'])
            ->disableColumn('user')
            ->setSettings('btnNew', false)
            ->addFilterPeriod('period', 'date', 'date', true);
    }

    protected function createViewsPageOptions(string $viewName = 'ListPageOption'): void
    {
        $this->addListView($viewName, 'PageOption', 'options', 'fa-solid fa-wrench')
            ->addOrderBy(['name'], 'name', 1)
            ->addOrderBy(['last_update'], 'last-update')
            ->addSearchFields(['name'])
            ->setSettings('btnNew', false);
    }

    protected function createViewsRole(string $viewName = 'EditRoleUser'): void
    {
        $this->addEditListView($viewName, 'RoleUser', 'roles', 'fa-solid fa-address-card')
            ->setInLine(true)
            ->disableColumn('user', true);
    }

    protected function deleteAction(): bool
    {
        // solo el admin puede borrar usuarios
        $this->permissions->allowDelete = $this->user->admin;

        // ningún usuario puede borrarse a sí mismo
        $codes = $this->request->request->getArray('codes');
        $code = $this->request->input('code', '');
        if ($code === $this->user->nick || in_array($this->user->nick, $codes, true)) {
            Tools::log()->warning('not-allowed-delete');
            return false;
        }

        return parent::deleteAction();
    }

    protected function editAction(): bool
    {
        // impedimos cambiar el nick: el nick es inmutable una vez creado
        $code = $this->request->input('code', '');
        if (
            false === $this->requestTargetMatches($code)
            || ($code !== '' && $this->request->input('nick', $code) !== $code)
        ) {
            Tools::log()->warning('not-allowed-modify');
            return false;
        }

        // autorizamos exactamente el usuario que se va a modificar
        $user = new User();
        $this->permissions->allowUpdate = $user->load($code) && $this->canUpdateUser($user);
        if ($this->permissions->allowUpdate) {
            $this->protectRestrictedFields($user);
        }

        // impedimos algunos cambios del propio usuario
        if ($this->request->input('code', '') === $this->user->nick) {
            if ($this->user->admin != (bool)$this->request->input('admin')) {
                // impedimos que el usuario se convierta en admin
                $this->permissions->allowUpdate = false;
            } elseif ($this->user->enabled != (bool)$this->request->input('enabled')) {
                // impedimos que el usuario se deshabilite a sí mismo
                $this->permissions->allowUpdate = false;
            }
        }
        $result = parent::editAction();

        // ¿estamos cambiando el idioma del usuario?
        if ($result && $this->tab('EditUser')->model->nick === $this->user->nick) {
            Tools::lang()->setLang($this->tab('EditUser')->model->langcode);

            $expire = time() + Tools::config('cookies_expire');
            $this->response->cookie('fsLang', $this->tab('EditUser')->model->langcode, $expire);
        }

        return $result;
    }

    protected function execAfterAction($action)
    {
        switch ($action) {
            case 'two-factor-enable':
                $this->twoFactorEnableAction();
                return;
        }

        parent::execAfterAction($action);
    }

    protected function execPreviousAction($action)
    {
        switch ($action) {
            case 'two-factor-disable':
                $this->twoFactorDisableAction();
                return true;

            case 'two-factor-verify':
                $this->twoFactorVerifyAction();
                return true;

            case 'close-sessions':
                $this->closeSessionsAction();
                return true;
        }

        return parent::execPreviousAction($action);
    }

    /**
     * Devuelve la lista de páginas a las que el usuario tiene acceso.
     *
     * @param User $user
     *
     * @return array
     */
    protected function getUserPages(User $user): array
    {
        $pageList = [];

        if ($user->admin) {
            foreach (Page::all([], ['name' => 'ASC']) as $page) {
                if (false === $page->showonmenu) {
                    continue;
                }

                $pageList[] = ['value' => $page->name, 'title' => $page->name];
            }

            return $pageList;
        }

        foreach (RoleUser::allWhereEq('nick', $user->nick) as $roleUser) {
            foreach ($roleUser->getRoleAccess() as $roleAccess) {
                $page = $roleAccess->getPage();
                if (false === $page->exists() || false === $page->showonmenu) {
                    continue;
                }

                $pageList[$roleAccess->pagename] = ['value' => $roleAccess->pagename, 'title' => $roleAccess->pagename];
            }
        }

        return $pageList;
    }

    protected function insertAction(): bool
    {
        // solo el admin puede crear usuarios
        $this->permissions->allowUpdate = $this->user->admin;

        return parent::insertAction();
    }

    /**
     * Procedimiento de carga de datos de la vista
     *
     * @param string $viewName
     * @param BaseView $view
     */
    protected function loadData($viewName, $view)
    {
        $nick = $this->mainTabModelValue('nick');

        switch ($viewName) {
            case 'EditRoleUser':
                $where = [Where::eq('nick', $nick)];
                $view->loadData('', $where, ['id' => 'DESC']);
                break;

            case 'EditUser':
                parent::loadData($viewName, $view);

                // si no puede, interrumpimos la petición para que ninguna acción posterior muestre el usuario
                if (false === $this->allowUpdate()) {
                    throw new KernelException('AccessDenied', Tools::trans('access-denied'));
                }

                $this->loadHomepageValues();
                $this->loadLanguageValues();

                // deshabilitamos los botones de opciones e imprimir
                $view->setSettings('btnOptions', false)
                    ->setSettings('btnPrint', false);

                if ($view->model->nick == $this->user->nick) {
                    // impedimos que el usuario se autodestruya
                    $view->setSettings('btnDelete', false);
                }

                // cerrar sesiones (solo para usuarios existentes): las propias, salvo la de este dispositivo
                if ($view->model->exists()) {
                    $isOwnUser = $view->model->nick === $this->user->nick;
                    $view->addButton([
                        'action' => 'close-sessions',
                        'color' => 'warning',
                        'confirm' => true,
                        'icon' => 'fa-solid fa-right-from-bracket',
                        'label' => $isOwnUser ? 'close-other-sessions' : 'close-sessions',
                    ]);
                }

                // autenticación en dos pasos (solo para usuarios existentes)
                if (false === $view->model->exists()) {
                    // nada
                } elseif ($view->model->two_factor_enabled) {
                    $view->addButton([
                        'action' => 'two-factor-disable',
                        'color' => 'warning',
                        'confirm' => true,
                        'icon' => 'fa-solid fa-shield-halved',
                        'label' => 'two-factor-auth-disable',
                    ]);
                } else {
                    $view->addButton([
                        'action' => 'two-factor-enable',
                        'color' => 'info',
                        'icon' => 'fa-solid fa-shield-halved',
                        'label' => 'two-factor-auth-enable',
                    ]);
                }

                // si el usuario es admin, ocultamos la pestaña EditRoleUser
                if ($view->model->admin && $this->hasTab('EditRoleUser')) {
                    $this->setSettings('EditRoleUser', 'active', false);
                }
                break;

            case 'ListEmailSent':
                $where = [Where::eq('nick', $nick)];
                $view->loadData('', $where);
                break;

            case 'ListPageOption':
                $where = [
                    Where::eq('nick', $nick),
                    Where::orIsNull('nick'),
                ];
                $view->loadData('', $where);

                // las opciones se abren con este usuario seleccionado y vuelven a esta pestaña
                $view->setSettings('rowUrlParams', [
                    'nick' => $nick,
                    'url' => $this->getModel()->url('edit') . '&activetab=' . $viewName,
                ]);
                break;
        }
    }

    /**
     * Carga la lista de páginas a las que el usuario tiene acceso y que pueden establecerse como página de inicio.
     */
    protected function loadHomepageValues(): void
    {
        if (false === $this->tab('EditUser')->model->exists()) {
            $this->tab('EditUser')->disableColumn('homepage');
            return;
        }

        $columnHomepage = $this->tab('EditUser')->columnForName('homepage');
        if ($columnHomepage && $columnHomepage->widget->getType() === 'select') {
            $userPages = $this->getUserPages($this->tab('EditUser')->model);
            $columnHomepage->widget->setValuesFromArray($userPages, false, true);
        }
    }

    /**
     * Carga los idiomas disponibles desde el traductor.
     */
    protected function loadLanguageValues(): void
    {
        $columnLangCode = $this->tab('EditUser')->columnForName('language');
        if ($columnLangCode && $columnLangCode->widget->getType() === 'select') {
            $langs = [];
            foreach (Tools::lang()->getAvailableLanguages() as $key => $value) {
                $langs[] = ['value' => $key, 'title' => $value];
            }

            $columnLangCode->widget->setValuesFromArray($langs, false);
        }
    }

    private function protectRestrictedFields(User $user): void
    {
        if ($this->user->admin) {
            return;
        }

        // estos campos no son editables por usuarios normales, aunque manipulen el formulario
        $fields = [
            'idempresa', 'codalmacen', 'codserie', 'codagente', 'level',
            'creationdate', 'lastactivity', 'lastip', 'lastbrowser',
        ];
        foreach ($fields as $field) {
            $this->request->request->set($field, $user->{$field});
        }

        foreach (['admin', 'enabled'] as $field) {
            if ($user->{$field}) {
                $this->request->request->set($field, 'TRUE');
            } else {
                $this->request->request->remove($field);
            }
        }
    }

    private function requestTargetMatches(string $code): bool
    {
        $queryCode = $this->request->query('code', '');
        return $queryCode === '' || $queryCode === $code;
    }

    protected function twoFactorDisableAction(): void
    {
        // cargamos el usuario por código
        $user = new User();
        $code = $this->request->input('code');
        if (false === $this->requestTargetMatches($code ?? '')) {
            Tools::log()->warning('not-allowed-update');
            return;
        } elseif (false === $user->load($code)) {
            Tools::log()->error('record-not-found');
            return;
        } elseif (false === $this->canUpdateUser($user)) {
            Tools::log()->warning('not-allowed-update');
            return;
        } elseif (!$this->validateFormToken()) {
            return;
        }

        // deshabilitamos la autenticación en dos pasos
        if (false === $user->disableTwoFactor()) {
            Tools::log()->error('record-save-error');
            return;
        }

        // guardamos el usuario con la autenticación en dos pasos deshabilitada
        if (false === $user->save()) {
            Tools::log()->error('record-save-error');
            return;
        }

        Tools::log()->notice('two-factor-auth-disabled');
    }

    protected function twoFactorEnableAction(): void
    {
        $user = $this->getModel();
        if (false === $user->exists()) {
            Tools::log()->error('record-not-found');
            return;
        } elseif (false === $this->canUpdateUser($user)) {
            Tools::log()->warning('not-allowed-update');
            return;
        } elseif (!$this->validateFormToken()) {
            return;
        } elseif ($user->two_factor_enabled) {
            // no volvemos a mostrar un secreto 2FA que ya está en uso
            Tools::log()->warning('not-allowed-modify');
            return;
        }

        if (empty($user->enableTwoFactor())) {
            Tools::log()->error('record-save-error');
            return;
        }

        // cargamos la plantilla de configuración de la autenticación en dos pasos
        $this->setTemplate('EditUserTwoFactor');
    }

    protected function twoFactorVerifyAction(): void
    {
        // cargamos el usuario por código
        $user = new User();
        $code = $this->request->queryOrInput('code');
        if (false === $user->load($code)) {
            Tools::log()->error('record-not-found');
            return;
        } elseif (false === $this->canUpdateUser($user)) {
            Tools::log()->warning('not-allowed-update');
            return;
        } elseif (!$this->validateFormToken()) {
            return;
        }

        // establecemos la clave secreta de la autenticación en dos pasos
        $secretKey = $this->request->input('two_factor_secret_key', '');
        if (empty($user->enableTwoFactor($secretKey))) {
            Tools::log()->error('two-factor-secret-key-empty');
            return;
        }

        // verificamos el código de la autenticación en dos pasos
        $twoFactorCode = $this->request->input('two_factor_code', '');
        if (false === $user->verifyTwoFactorCode($twoFactorCode)) {
            Tools::log()->error('two-factor-code-invalid');
            return;
        }

        // guardamos el usuario con la autenticación en dos pasos habilitada
        if (false === $user->save()) {
            Tools::log()->error('record-save-error');
            return;
        }

        Tools::log()->notice('two-factor-auth-enabled');
    }
}
