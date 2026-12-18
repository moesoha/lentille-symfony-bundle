<?php declare(strict_types=1);

namespace Lentille\SymfonyBundle\Controller;

use Lentille\SymfonyBundle\Attribute\Api;
use Lentille\SymfonyBundle\Exception\ErrorExtraDataInterface;
use Lentille\SymfonyBundle\Exception\ErrorExtraDataNormalizableInterface;
use Lentille\SymfonyBundle\Exception\TranslatableExceptionInterface;
use Lentille\SymfonyBundle\Frontend\FrontendRendererInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsController]
class ErrorController {
	public function __construct(
		#[Autowire(value: '%kernel.environment%')] private readonly string $environment,
		private readonly ?NormalizerInterface $normalizer,
		private readonly ?TranslatorInterface $translator,
		private readonly ?AuthorizationCheckerInterface $authorizationChecker,
		private readonly ?FrontendRendererInterface $renderer,
		private readonly array $traceRoles
	) { }

	public function __invoke(RequestStack $requestStack): Response {
		$errorRequest = $requestStack->getCurrentRequest();
		$request = $requestStack->getParentRequest() ?? $errorRequest;
		$exception = $errorRequest->attributes->get('exception');
		if(!$exception instanceof \Throwable) {
			throw new \InvalidArgumentException('No exception in Request');
		}
		$useJson = $this->shouldReturnJson($request);
		$showTrace = $this->shouldShowTrace();

		$responseHeaders = [];
		$data = [
			'errorCode' => 500,
			'errorType' => $exception::class,
			'errorMessage' => $exception->getMessage(),
			'errorData' => [':' => 0]
		];
		if($exception instanceof HttpExceptionInterface) {
			$data['errorCode'] = $exception->getStatusCode();
			$responseHeaders = array_merge($responseHeaders, $exception->getHeaders());
		} else if (!$showTrace && !($exception instanceof \InvalidArgumentException)) {
			$data['errorMessage'] = 'Internal Error';
		}
		if($exception instanceof ErrorExtraDataInterface) {
			if($this->normalizer) {
				if($exception instanceof ErrorExtraDataNormalizableInterface) {
					$context = $exception->getExtraDataNormalizeContext();
				}
				$data['errorData'] = $this->normalizer->normalize($exception->getExtraData(), 'json', $context ?? []);
			} else {
				$data['errorData'] = $exception->getExtraData();
			}
		}

		if($showTrace) {
			$data['errorTrace'] = $exception->getTraceAsString();
			$exex = $exception;
			while($exex = $exex->getPrevious()) {
				$data['errorTrace'] .= "\n\n========== ".$exex::class." ==========\n";
				$data['errorTrace'] .= $exex->getTraceAsString();
			}
			$data['errorTrace'] = mb_scrub($data['errorTrace'], 'utf-8');
		}

		if($exception instanceof \Exception) {
			$this->exceptionMessageHandler($exception, $data);
		}

		$data['errorMessage'] = mb_scrub($data['errorMessage'], 'utf-8');
		return $useJson
			? new JsonResponse($data, $data['errorCode'], $responseHeaders)
			: $this->render($data, $data['errorCode'], $responseHeaders)
		;
	}

	private function exceptionMessageHandler(\Exception $exception, array &$data): void {
		$previous = $exception->getPrevious();
		if(
			($previous instanceof AuthenticationException) ||
			($previous instanceof AccessDeniedException)
		) {
			$exception = $previous;
		}

		if($exception instanceof AuthenticationException) {
			$data['errorCode'] = Response::HTTP_UNAUTHORIZED;
			$data['errorMessage'] = $this->trans(
				$exception->getMessageKey(),
				$exception->getMessageData(),
				'security'
			);
			return;
		} else if($exception instanceof AccessDeniedException) {
			$data['errorCode'] = Response::HTTP_FORBIDDEN;
			if(class_exists(AccessDecision::class) && ($decision = $exception->getAccessDecision())) {
				$messages = [];
				foreach($decision->votes as $vote) {
					if($vote->result !== VoterInterface::ACCESS_DENIED) continue;
					foreach($vote->reasons as $reason) {
						$messages[] = $this->trans($reason);
					}
				}
				if($messages) {
					$data['errorMessage'] = implode(' ', $messages);
					return;
				}
			}
		} else if($exception instanceof TranslatableExceptionInterface) {
			$data['errorMessage'] = $this->trans(
				$exception->getMessageKey(),
				$exception->getMessageData(),
				$exception->getMessageDomain() ?: 'exceptions'
			);
			return;
		}

		$data['errorMessage'] = $this->trans($data['errorMessage']);
	}

	private function trans(string $key, array $data = [], string $domain = 'exceptions'): string {
		if(!$this->translator) return strtr($key, $data);
		return $this->translator->trans($key, $data, $domain);
	}

	protected function render(array $data, int $status, array $headers): Response {
		return $this->renderer->render('error', $data, $status, $headers);
	}

	private function shouldShowTrace(): bool {
		if($this->environment === 'dev') return true;
		if(!$this->authorizationChecker) return false;
		try {
			foreach($this->traceRoles as $role) {
				if($this->authorizationChecker->isGranted($role)) return true;
			}
		} catch(AuthenticationCredentialsNotFoundException) {
		}
		return false;
	}

	private function shouldReturnJson(Request $request): bool {
		if(!$this->renderer) return true;
		if($this->renderer->isContentRequest($request)) return false;
		if(
			($request->getRequestFormat() === 'json') ||
			($request->getContentTypeFormat() === 'json') ||
			(($request->getAcceptableContentTypes()[0] ?? '') === 'application/json')
		) return true;

		return $this->isApiController($request->attributes->get('_controller'));
	}

	private function isApiController(mixed $controller): bool {
		if(is_string($controller)) {
			$controller = explode('::', $controller, 2);
		} else if(is_object($controller) && !($controller instanceof \Closure)) {
			$controller = [$controller];
		}
		if(!is_array($controller)) return false;

		[$class, $method] = [$controller[0] ?? null, $controller[1] ?? '__invoke'];
		if((!is_string($class) && !is_object($class)) || !is_string($method)) return false;

		try {
			$reflection = new \ReflectionClass($class);
		} catch(\ReflectionException) {
			return false;
		}

		if($reflection->getAttributes(Api::class)) {
			return true;
		}
		if(($reflection->hasMethod($method) && $reflection->getMethod($method)->getAttributes(Api::class))) {
			return true;
		}
		return false;
	}
}
