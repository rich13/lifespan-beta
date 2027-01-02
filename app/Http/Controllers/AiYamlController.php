<?php

namespace App\Http\Controllers;

use App\Services\Ai\SchemaGuidedImproveBrief;
use App\Services\AiYamlCreatorService;
use App\Services\SlackNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AiYamlController extends Controller
{
    private ?AiYamlCreatorService $aiService = null;
    private SlackNotificationService $slackService;

    public function __construct(SlackNotificationService $slackService)
    {
        $this->slackService = $slackService;
        // Apply admin middleware only to show and getPlaceholderSpans methods
        $this->middleware('admin')->only(['show', 'getPlaceholderSpans']);
    }

    /**
     * Get the AI service, creating it only when needed
     */
    private function getAiService(): AiYamlCreatorService
    {
        if ($this->aiService === null) {
            $this->aiService = app(AiYamlCreatorService::class);
        }
        return $this->aiService;
    }

    /**
     * Generate YAML for a person using AI
     */
    public function generatePersonYaml(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'disambiguation' => 'nullable|string|max:500'
        ]);

        try {
            $aiService = $this->getAiService();
            $result = $aiService->generatePersonYaml(
                $validated['name'],
                $validated['disambiguation'] ?? null
            );

            if (!$result['success']) {
                // Send Slack notification for failed AI generation
                $this->slackService->notifyAiYamlGenerated($validated['name'], false, $result['error']);
                
                return response()->json([
                    'success' => false,
                    'error' => $result['error']
                ], 500);
            }

            // Send Slack notification for successful AI generation
            $this->slackService->notifyAiYamlGenerated($validated['name'], true);

            // Validate the generated YAML
            $validation = $aiService->validateYaml($result['yaml']);
            
            return response()->json([
                'success' => true,
                'yaml' => $result['yaml'],
                'valid' => $validation['valid'],
                'usage' => $result['usage'] ?? null,
                'validation_error' => $validation['valid'] ? null : $validation['error']
            ]);

        } catch (\Exception $e) {
            Log::error('AI YAML generation error', [
                'error' => $e->getMessage(),
                'name' => $validated['name'],
                'disambiguation' => $validated['disambiguation'] ?? null
            ]);

            // Send Slack notification for failed AI generation
            $this->slackService->notifyAiYamlGenerated($validated['name'], false, $e->getMessage());

            return response()->json([
                'success' => false,
                'error' => 'Failed to generate YAML: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Improve existing YAML for a person using AI
     */
    public function improvePersonYaml(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'existing_yaml' => 'required|string',
            'disambiguation' => 'nullable|string|max:500'
        ]);

        try {
            $aiService = $this->getAiService();
            $result = $aiService->improvePersonYaml(
                $validated['name'],
                $validated['existing_yaml'],
                $validated['disambiguation'] ?? null
            );

            if (!$result['success']) {
                // Send Slack notification for failed AI improvement
                $this->slackService->notifyAiYamlGenerated($validated['name'], false, $result['error']);
                
                return response()->json([
                    'success' => false,
                    'error' => $result['error']
                ], 500);
            }

            // Send Slack notification for successful AI improvement
            $this->slackService->notifyAiYamlGenerated($validated['name'], true);

            // Validate the generated YAML
            $validation = $aiService->validateYaml($result['yaml']);
            
            return response()->json([
                'success' => true,
                'yaml' => $result['yaml'],
                'valid' => $validation['valid'],
                'usage' => $result['usage'] ?? null,
                'validation_error' => $validation['valid'] ? null : $validation['error']
            ]);

        } catch (\Exception $e) {
            Log::error('AI YAML improvement error', [
                'error' => $e->getMessage(),
                'name' => $validated['name'],
                'disambiguation' => $validated['disambiguation'] ?? null
            ]);

            // Send Slack notification for failed AI improvement
            $this->slackService->notifyAiYamlGenerated($validated['name'], false, $e->getMessage());

            return response()->json([
                'success' => false,
                'error' => 'Failed to improve YAML: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Generate YAML for an organisation using AI
     */
    public function generateOrganisationYaml(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'disambiguation' => 'nullable|string|max:500'
        ]);

        try {
            $aiService = $this->getAiService();
            $result = $aiService->generateOrganisationYaml(
                $validated['name'],
                $validated['disambiguation'] ?? null
            );

            if (!$result['success']) {
                // Send Slack notification for failed AI generation
                $this->slackService->notifyAiYamlGenerated($validated['name'], false, $result['error']);
                
                return response()->json([
                    'success' => false,
                    'error' => $result['error']
                ], 500);
            }

            // Send Slack notification for successful AI generation
            $this->slackService->notifyAiYamlGenerated($validated['name'], true);

            // Validate the generated YAML
            $validation = $aiService->validateYaml($result['yaml']);
            
            return response()->json([
                'success' => true,
                'yaml' => $result['yaml'],
                'valid' => $validation['valid'],
                'usage' => $result['usage'] ?? null,
                'validation_error' => $validation['valid'] ? null : $validation['error']
            ]);

        } catch (\Exception $e) {
            Log::error('AI YAML generation error for organisation', [
                'error' => $e->getMessage(),
                'name' => $validated['name'],
                'disambiguation' => $validated['disambiguation'] ?? null
            ]);

            // Send Slack notification for failed AI generation
            $this->slackService->notifyAiYamlGenerated($validated['name'], false, $e->getMessage());

            return response()->json([
                'success' => false,
                'error' => 'Failed to generate YAML: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Improve existing YAML for an organisation using AI
     */
    public function improveOrganisationYaml(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'existing_yaml' => 'required|string',
            'disambiguation' => 'nullable|string|max:500'
        ]);

        try {
            $aiService = $this->getAiService();
            $result = $aiService->improveOrganisationYaml(
                $validated['name'],
                $validated['existing_yaml'],
                $validated['disambiguation'] ?? null
            );

            if (!$result['success']) {
                // Send Slack notification for failed AI improvement
                $this->slackService->notifyAiYamlGenerated($validated['name'], false, $result['error']);
                
                return response()->json([
                    'success' => false,
                    'error' => $result['error']
                ], 500);
            }

            // Send Slack notification for successful AI improvement
            $this->slackService->notifyAiYamlGenerated($validated['name'], true);

            // Validate the generated YAML
            $validation = $aiService->validateYaml($result['yaml']);
            
            return response()->json([
                'success' => true,
                'yaml' => $result['yaml'],
                'valid' => $validation['valid'],
                'usage' => $result['usage'] ?? null,
                'validation_error' => $validation['valid'] ? null : $validation['error']
            ]);

        } catch (\Exception $e) {
            Log::error('AI YAML improvement error for organisation', [
                'error' => $e->getMessage(),
                'name' => $validated['name'],
                'disambiguation' => $validated['disambiguation'] ?? null
            ]);

            // Send Slack notification for failed AI improvement
            $this->slackService->notifyAiYamlGenerated($validated['name'], false, $e->getMessage());

            return response()->json([
                'success' => false,
                'error' => 'Failed to improve YAML: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Generate YAML for any span type using AI
     */
    public function generateYaml(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'span_type' => 'required|string|max:100',
            'disambiguation' => 'nullable|string|max:500',
            'approach' => 'nullable|string|in:classic,relationships',
        ]);

        $approach = $validated['approach'] ?? 'classic';
        if ($approach === 'classic' && !AiYamlCreatorService::supportsAiImprovement($validated['span_type'])) {
            return response()->json([
                'success' => false,
                'error' => 'Classic research is not available for this span type.',
            ], 422);
        }
        if ($approach === 'relationships' && !AiYamlCreatorService::supportsRelationshipResearch($validated['span_type'])) {
            return response()->json([
                'success' => false,
                'error' => 'Relationship research is not available for this span type.',
            ], 422);
        }

        try {
            $aiService = $this->getAiService();
            $result = $approach === 'relationships'
                ? $aiService->generateYamlFromRelationships(
                    $validated['name'],
                    $validated['span_type'],
                    $validated['disambiguation'] ?? null
                )
                : $aiService->generateYaml(
                    $validated['name'],
                    $validated['span_type'],
                    $validated['disambiguation'] ?? null
                );
            $result['approach'] = $approach;

            if (!$result['success']) {
                // Send Slack notification for failed AI generation
                $this->slackService->notifyAiYamlGenerated($validated['name'], false, $result['error']);
                
                return response()->json([
                    'success' => false,
                    'error' => $result['error']
                ], 500);
            }

            // Validate the generated YAML
            $validation = $aiService->validateYaml($result['yaml']);
            $result['valid'] = $validation['valid'];
            if (!$validation['valid']) {
                $result['validation_error'] = $validation['error'];
            }

            // Send Slack notification for successful AI generation
            $this->slackService->notifyAiYamlGenerated($validated['name'], true, null, $result['usage']);

            return response()->json($result);

        } catch (\Exception $e) {
            Log::error('Error generating YAML', [
                'error' => $e->getMessage(),
                'name' => $validated['name'] ?? 'unknown',
                'span_type' => $validated['span_type'] ?? 'unknown',
                'disambiguation' => $validated['disambiguation'] ?? null
            ]);

            return response()->json([
                'success' => false,
                'error' => 'An error occurred while generating the YAML'
            ], 500);
        }
    }

    /**
     * Identify what kind of span a query refers to. Nothing is saved.
     */
    public function identifySpan(Request $request)
    {
        $validated = $request->validate([
            'query' => 'required|string|max:255',
            'hint' => 'nullable|string|max:500',
            'span_type' => 'nullable|string|max:100',
            'subtype' => 'nullable|string|max:100',
            'description' => 'nullable|string|max:2000',
            'sources' => 'nullable|array|max:20',
            'sources.*' => 'nullable|string|max:500',
        ]);

        try {
            $existing = null;
            if (
                filled($validated['span_type'] ?? null)
                || filled($validated['subtype'] ?? null)
                || filled($validated['description'] ?? null)
                || !empty($validated['sources'])
            ) {
                $existing = [
                    'span_type' => $validated['span_type'] ?? null,
                    'subtype' => $validated['subtype'] ?? null,
                    'description' => $validated['description'] ?? null,
                    'sources' => array_values(array_filter($validated['sources'] ?? [])),
                ];
            }

            $result = $this->getAiService()->identifySpan(
                $validated['query'],
                $validated['hint'] ?? null,
                $existing
            );

            if (!$result['success']) {
                return response()->json([
                    'success' => false,
                    'error' => $result['error'] ?? 'Failed to identify this span'
                ], 422);
            }

            return response()->json($result);
        } catch (\Exception $e) {
            Log::error('Error identifying span', [
                'error' => $e->getMessage(),
                'query' => $validated['query'] ?? 'unknown',
            ]);

            return response()->json([
                'success' => false,
                'error' => 'An error occurred while identifying the span'
            ], 500);
        }
    }

    /**
     * Improve existing YAML for any span type using AI
     */
    public function improveYaml(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'span_type' => 'required|string|in:person,organisation,place,event,thing,band',
            'yaml' => 'required|string',
            'disambiguation' => 'nullable|string|max:500'
        ]);

        try {
            $aiService = $this->getAiService();
            $result = $aiService->improveYaml(
                $validated['name'],
                $validated['yaml'],
                $validated['span_type'],
                $validated['disambiguation'] ?? null
            );

            if (!$result['success']) {
                // Send Slack notification for failed AI improvement
                $this->slackService->notifyAiYamlGenerated($validated['name'], false, $result['error']);
                
                return response()->json([
                    'success' => false,
                    'error' => $result['error']
                ], 500);
            }

            // Validate the generated YAML
            $validation = $aiService->validateYaml($result['yaml']);
            $result['valid'] = $validation['valid'];
            if (!$validation['valid']) {
                $result['validation_error'] = $validation['error'];
            }

            // Send Slack notification for successful AI improvement
            $this->slackService->notifyAiYamlGenerated($validated['name'], true, null, $result['usage']);

            return response()->json($result);

        } catch (\Exception $e) {
            Log::error('Error improving YAML', [
                'error' => $e->getMessage(),
                'name' => $validated['name'] ?? 'unknown',
                'span_type' => $validated['span_type'] ?? 'unknown',
                'disambiguation' => $validated['disambiguation'] ?? null
            ]);

            return response()->json([
                'success' => false,
                'error' => 'An error occurred while improving the YAML'
            ], 500);
        }
    }

    /**
     * Improve existing YAML from the live span and connection schema.
     * Parallel to improveYaml(); the handwritten prompts are not used.
     */
    public function improveYamlFromSchema(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'span_type' => 'required|string|max:100',
            'yaml' => 'required|string',
            'disambiguation' => 'nullable|string|max:500'
        ]);

        if (!SchemaGuidedImproveBrief::supports($validated['span_type'])) {
            return response()->json([
                'success' => false,
                'error' => 'Schema-guided improvement is not available for this span type.'
            ], 422);
        }

        try {
            $aiService = $this->getAiService();
            $result = $aiService->improveYamlFromSchema(
                $validated['name'],
                $validated['yaml'],
                $validated['span_type'],
                $validated['disambiguation'] ?? null
            );

            if (!$result['success']) {
                $this->slackService->notifyAiYamlGenerated($validated['name'], false, $result['error']);

                return response()->json([
                    'success' => false,
                    'error' => $result['error']
                ], 500);
            }

            $validation = $aiService->validateYaml($result['yaml']);
            $result['valid'] = $validation['valid'];
            $result['approach'] = 'schema';
            if (!$validation['valid']) {
                $result['validation_error'] = $validation['error'];
            }

            $this->slackService->notifyAiYamlGenerated($validated['name'], true, null, $result['usage']);

            return response()->json($result);
        } catch (\Exception $e) {
            Log::error('Error improving YAML from schema', [
                'error' => $e->getMessage(),
                'name' => $validated['name'] ?? 'unknown',
                'span_type' => $validated['span_type'] ?? 'unknown',
                'disambiguation' => $validated['disambiguation'] ?? null
            ]);

            return response()->json([
                'success' => false,
                'error' => 'An error occurred while improving the YAML'
            ], 500);
        }
    }

    /**
     * Improve existing YAML from the live relationships, keeping the research rules.
     * The handwritten per-type prompts are not used.
     */
    public function improveYamlFromRelationships(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'span_type' => 'required|string|in:person,organisation,place,event,thing,band',
            'yaml' => 'required|string',
            'disambiguation' => 'nullable|string|max:500'
        ]);

        try {
            $aiService = $this->getAiService();
            $result = $aiService->improveYamlFromRelationships(
                $validated['name'],
                $validated['yaml'],
                $validated['span_type'],
                $validated['disambiguation'] ?? null
            );

            if (!$result['success']) {
                $this->slackService->notifyAiYamlGenerated($validated['name'], false, $result['error']);

                return response()->json([
                    'success' => false,
                    'error' => $result['error']
                ], 500);
            }

            $validation = $aiService->validateYaml($result['yaml']);
            $result['valid'] = $validation['valid'];
            $result['approach'] = 'relationships';
            if (!$validation['valid']) {
                $result['validation_error'] = $validation['error'];
            }

            $this->slackService->notifyAiYamlGenerated($validated['name'], true, null, $result['usage']);

            return response()->json($result);
        } catch (\Exception $e) {
            Log::error('Error improving YAML from relationships', [
                'error' => $e->getMessage(),
                'name' => $validated['name'] ?? 'unknown',
                'span_type' => $validated['span_type'] ?? 'unknown',
                'disambiguation' => $validated['disambiguation'] ?? null
            ]);

            return response()->json([
                'success' => false,
                'error' => 'An error occurred while improving the YAML'
            ], 500);
        }
    }

    /**
     * Show the AI YAML generator interface
     */
    public function show()
    {
        return view('ai-yaml-generator.index');
    }

    /**
     * Get placeholder spans that are not connections
     */
    public function getPlaceholderSpans()
    {
        try {
            $placeholders = \App\Models\Span::where('state', 'placeholder')
                ->where('type_id', 'person') // Only show person spans for now
                ->orderBy('created_at', 'desc')
                ->limit(20) // Limit to 20 most recent
                ->get(['id', 'name', 'type_id', 'created_at'])
                ->map(function ($span) {
                    return [
                        'id' => $span->id,
                        'name' => $span->name,
                        'type_id' => $span->type_id,
                        'created_at' => $span->created_at->format('Y-m-d H:i:s')
                    ];
                });

            return response()->json([
                'success' => true,
                'placeholders' => $placeholders
            ]);

        } catch (\Exception $e) {
            Log::error('Error fetching placeholder spans', [
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'error' => 'Failed to fetch placeholder spans: ' . $e->getMessage()
            ], 500);
        }
    }
} 