<?php
declare(strict_types=1);

namespace App\Controller;

use App\Model\Entity\Member;
use App\Services\GatheringStaffService;
use Authorization\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Exception;

/**
 * GatheringStaff Controller
 *
 * Manages staff assignments for gatherings including stewards and other roles.
 *
 * @property \App\Model\Table\GatheringStaffTable $GatheringStaff
 * @method \App\Model\Entity\GatheringStaff[]|\Cake\Datasource\ResultSetInterface paginate($object = null, array $settings = [])
 */
class GatheringStaffController extends AppController
{
    /**
     * Initialize controller
     *
     * @return void
     */
    public function initialize(): void
    {
        parent::initialize();

        // SECURITY: Skip authorization for getMemberContactInfo since it has its own checks
        $this->Authorization->skipAuthorization(['getMemberContactInfo']);
    }

    /**
     * Add method - Add a staff member to a gathering
     *
     * @param int|null $gatheringId Gathering ID
     * @return \Cake\Http\Response|null|void Redirects on successful add, renders view otherwise.
     */
    public function add(?int $gatheringId = null)
    {
        if (!$gatheringId) {
            throw new NotFoundException(__('Gathering not specified'));
        }

        // Load the gathering to verify it exists and for authorization
        $gathering = $this->GatheringStaff->Gatherings->get($gatheringId);
        $this->Authorization->authorize($gathering, 'edit');

        if ($this->request->is('post')) {
            $staff = (new GatheringStaffService())->create(
                $gatheringId,
                (array)$this->request->getData(),
                $this->actorId(),
                fn(Member $member): bool => $this->Authorization->can($member, 'viewPii'),
            );

            if (!$staff->isNew()) {
                $this->Flash->success(__('The staff member has been added.'));

                return $this->redirect(['controller' => 'Gatherings', 'action' => 'view', $gathering->public_id]);
            }

            // If save failed, redirect back with error
            $this->Flash->error(__('The staff member could not be added. Please check the form and try again.'));

            // Add validation errors to flash if any
            if ($staff->hasErrors()) {
                $errors = [];
                foreach ($staff->getErrors() as $field => $fieldErrors) {
                    foreach ($fieldErrors as $error) {
                        $errors[] = "$field: $error";
                    }
                }
                if (!empty($errors)) {
                    $this->Flash->error(__('Validation errors: {0}', implode(', ', $errors)));
                }
            }

            return $this->redirect(['controller' => 'Gatherings', 'action' => 'view', $gathering->public_id]);
        }

        // This shouldn't be reached in normal flow since we're using modals
        // But if someone accesses this directly, redirect to gathering view
        $this->Flash->warning(__('Please use the Add Staff button on the gathering page.'));

        return $this->redirect(['controller' => 'Gatherings', 'action' => 'view', $gathering->public_id]);
    }

    /**
     * Edit method - Edit a staff member
     *
     * @param int|null $id Staff ID.
     * @return \Cake\Http\Response|null|void Redirects on successful edit, renders view otherwise.
     * @throws \Cake\Http\Exception\NotFoundException When record not found.
     */
    public function edit(?int $id = null)
    {
        $staff = $this->GatheringStaff->get($id, [
            'contain' => ['Gatherings', 'Members'],
        ]);

        // Authorize based on the gathering
        $this->Authorization->authorize($staff->gathering, 'edit');

        if ($this->request->is(['patch', 'post', 'put'])) {
            $gatheringPublicId = $staff->gathering->public_id;
            $staff = (new GatheringStaffService())->update(
                (int)$staff->gathering_id,
                (int)$staff->id,
                (array)$this->request->getData(),
                $this->actorId(),
            );
            if (!$staff->hasErrors()) {
                $this->Flash->success(__('The staff member has been updated.'));

                return $this->redirect(['controller' => 'Gatherings', 'action' => 'view', $gatheringPublicId]);
            }

            // If save failed, redirect back with error
            $this->Flash->error(__('The staff member could not be updated. Please check the form and try again.'));

            // Add validation errors to flash if any
            if ($staff->hasErrors()) {
                $errors = [];
                foreach ($staff->getErrors() as $field => $fieldErrors) {
                    foreach ($fieldErrors as $error) {
                        $errors[] = "$field: $error";
                    }
                }
                if (!empty($errors)) {
                    $this->Flash->error(__('Validation errors: {0}', implode(', ', $errors)));
                }
            }

            return $this->redirect(['controller' => 'Gatherings', 'action' => 'view', $gatheringPublicId]);
        }

        // This shouldn't be reached in normal flow since we're using modals
        // But if someone accesses this directly, redirect to gathering view
        $this->Flash->warning(__('Please use the Edit button on the gathering page.'));

        return $this->redirect(['controller' => 'Gatherings', 'action' => 'view', $staff->gathering->public_id]);
    }

    /**
     * Delete method - Remove a staff member from a gathering
     *
     * @param int|null $id Staff ID.
     * @return \Cake\Http\Response|null Redirects to gathering view.
     * @throws \Cake\Http\Exception\NotFoundException When record not found.
     */
    public function delete(?int $id = null)
    {
        $this->request->allowMethod(['post', 'delete']);
        $staff = $this->GatheringStaff->get($id, [
            'contain' => ['Gatherings'],
        ]);

        // Authorize based on the gathering
        $this->Authorization->authorize($staff->gathering, 'edit');

        $gatheringPublicId = $staff->gathering->public_id;

        if ((new GatheringStaffService())->delete((int)$staff->gathering_id, (int)$staff->id)) {
            $this->Flash->success(__('The staff member has been removed.'));
        } else {
            $this->Flash->error(__('The staff member could not be removed. Please, try again.'));
        }

        return $this->redirect(['controller' => 'Gatherings', 'action' => 'view', $gatheringPublicId]);
    }

    /**
     * AJAX method to get member contact info using public IDs
     *
     * Requires gathering editing and target-member PII permission.
     * Public identifiers do not grant access to contact details.
     *
     * @return \Cake\Http\Response|null JSON response
     */
    public function getMemberContactInfo()
    {
        $this->request->allowMethod(['get']);
        $this->viewBuilder()->setClassName('Json');

        $memberPublicId = $this->request->getQuery('member_public_id');
        $gatheringPublicId = $this->request->getQuery('gathering_public_id');

        if (!$memberPublicId || !$gatheringPublicId) {
            $this->set('data', ['error' => 'Member public ID and Gathering public ID required']);
            $this->viewBuilder()->setOption('serialize', 'data');

            return;
        }

        try {
            // SECURITY CHECK: Verify user can edit this gathering
            // Target-member authorization below separately protects contact information.
            $gathering = $this->GatheringStaff->Gatherings->find('byPublicId', [$gatheringPublicId])->firstOrFail();
            $this->Authorization->authorize($gathering, 'edit');

            // Only after authorization passes, fetch member info
            $member = $this->GatheringStaff->Members->find('byPublicId', [$memberPublicId])
                ->select(['id', 'public_id', 'branch_id', 'parent_id', 'birth_month', 'birth_year',
                    'sca_name', 'email_address', 'phone_number'])
                ->firstOrFail();

            $this->Authorization->authorize($member, 'viewPii');

            $this->set('data', [
                'email' => $member->email_address,
                'phone' => $member->phone_number,
            ]);
        } catch (ForbiddenException $e) {
            $this->response = $this->response->withStatus(403);
            $this->set('data', ['error' => 'Not authorized to access this information']);
        } catch (Exception $e) {
            $this->set('data', ['error' => 'Member or gathering not found']);
        }

        $this->viewBuilder()->setOption('serialize', 'data');
    }

    /**
     * Authenticated member ID recorded on staff writes.
     *
     * @return int
     */
    private function actorId(): int
    {
        return (int)$this->Authentication->getIdentity()->getIdentifier();
    }
}
