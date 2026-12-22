<?php

namespace site7\studio\controllers;

use craft\web\Controller;
use site7\studio\Site7Studio;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The live log of a background command (services/support/CommandJobs):
 * Design install/update/version/remove and Library updates. Admins only.
 */
class JobsController extends Controller
{
    public function actionView(string $id): Response
    {
        $this->requireAdmin(false);
        $job = Site7Studio::getInstance()->commandJobs->status($id) ?? throw new NotFoundHttpException('Job not found');

        return $this->renderTemplate('site7-studio/jobs/view', ['job' => $job]);
    }

    /** Polled by the job page. Kept lean: during a Theme update, vendor/ may be replaced. */
    public function actionStatus(string $id): Response
    {
        $this->requireAdmin(false);
        $this->requireAcceptsJson();

        return $this->asJson(Site7Studio::getInstance()->commandJobs->status($id) ?? ['error' => 'Job not found']);
    }
}
