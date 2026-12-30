import 'dart:async';
import 'dart:io';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:path_provider/path_provider.dart';
import 'package:open_filex/open_filex.dart';
import '../api/api_client.dart';
import '../models/individual_student_report_model.dart';
import '../theme/app_theme.dart';

class IndividualStudentReportScreen extends StatefulWidget {
  const IndividualStudentReportScreen({super.key});

  @override
  State<IndividualStudentReportScreen> createState() =>
      _IndividualStudentReportScreenState();
}

class _IndividualStudentReportScreenState
    extends State<IndividualStudentReportScreen> {
  final TextEditingController _searchController = TextEditingController();
  Timer? _debounce;

  List<Map<String, dynamic>> _students = [];
  Map<String, dynamic>? _selectedStudent;
  bool _searching = false;
  bool _loadingReport = false;
  bool _downloadingPdf = false;
  IndividualReportResponse? _reportData;
  String? _error;

  static const Map<String, String> _subjectLabels = {
    'phy': 'Phy',
    'che': 'Che',
    'bot': 'Bot',
    'zoo': 'Zoo',
    'bio': 'Bio',
  };

  @override
  void initState() {
    super.initState();
    _fetchStudents('');
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _searchController.dispose();
    super.dispose();
  }

  Future<void> _fetchStudents(String query) async {
    setState(() => _searching = true);
    try {
      final dio = ApiClient().dio;
      final res =
          await dio.get('/admin/individual_student_report', queryParameters: {
        if (query.isNotEmpty) 'search': query,
        'limit': 30,
      });
      if (res.data != null && res.data['status'] == true) {
        final list = res.data['students'] as List? ?? [];
        setState(() => _students =
            list.map((e) => Map<String, dynamic>.from(e as Map)).toList());
      }
    } catch (e) {
      debugPrint('fetch students error $e');
    } finally {
      if (mounted) setState(() => _searching = false);
    }
  }

  void _onSearchChanged(String v) {
    _debounce?.cancel();
    _debounce = Timer(const Duration(milliseconds: 400), () {
      _fetchStudents(v.trim());
    });
  }

  Future<void> _viewReport() async {
    if (_selectedStudent == null) {
      ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('Please select a student')));
      return;
    }
    setState(() {
      _loadingReport = true;
      _error = null;
      _reportData = null;
    });
    try {
      final dio = ApiClient().dio;
      final res = await dio.post('/admin/individual_student_report', data: {
        'student_id': _selectedStudent!['student_id'].toString(),
        'preview': '1',
      });
      if (res.data != null && res.data['status'] == true) {
        setState(
            () => _reportData = IndividualReportResponse.fromJson(res.data));
      } else {
        setState(
            () => _error = res.data?['message'] ?? 'Failed to load report');
      }
    } on DioException catch (e) {
      String msg = 'Failed to load report';
      if (e.response?.data != null && e.response?.data is Map) {
        msg = e.response?.data['message']?.toString() ?? msg;
      }
      setState(() => _error = msg);
    } catch (e) {
      setState(() => _error = e.toString());
    } finally {
      if (mounted) setState(() => _loadingReport = false);
    }
  }

  Future<void> _downloadPdf() async {
    if (_selectedStudent == null) {
      ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('Please select a student')));
      return;
    }
    setState(() => _downloadingPdf = true);
    try {
      final dio = ApiClient().dio;
      final studentId = _selectedStudent!['student_id'].toString();
      final res = await dio.post(
        '/admin/individual_student_report',
        data: {'student_id': studentId, 'download': 'pdf'},
        options: Options(responseType: ResponseType.bytes),
      );
      if (res.data != null && res.data is List<int> || res.data is List) {
        final bytes = res.data is List<int>
            ? res.data as List<int>
            : (res.data as List).cast<int>();
        if (bytes.isEmpty) throw Exception('Empty PDF');
        final dir = await getTemporaryDirectory();
        final file =
            File('${dir.path}/${studentId}_IndividualStudentReport.pdf');
        await file.writeAsBytes(bytes, flush: true);
        final result = await OpenFilex.open(file.path);
        if (result.type != ResultType.done && mounted) {
          ScaffoldMessenger.of(context).showSnackBar(SnackBar(
              content: Text('Saved to ${file.path} - ${result.message}')));
        }
      } else if (res.data is String && (res.data as String).isNotEmpty) {
        final bytes = (res.data as String).codeUnits;
        final dir = await getTemporaryDirectory();
        final file =
            File('${dir.path}/${studentId}_IndividualStudentReport.pdf');
        await file.writeAsBytes(bytes, flush: true);
        await OpenFilex.open(file.path);
      } else {
        final bytes = res.data;
        if (bytes is List<int>) {
          final dir = await getTemporaryDirectory();
          final file =
              File('${dir.path}/${studentId}_IndividualStudentReport.pdf');
          await file.writeAsBytes(bytes, flush: true);
          await OpenFilex.open(file.path);
        }
      }
    } on DioException catch (e) {
      String msg = 'PDF download failed';
      if (e.response?.data != null) {
        try {
          if (e.response?.data is List<int>) {
            msg = String.fromCharCodes(e.response?.data as List<int>);
          }
        } catch (_) {}
      }
      if (mounted)
        ScaffoldMessenger.of(context).showSnackBar(
            SnackBar(content: Text(msg), backgroundColor: AppColors.error));
    } catch (e) {
      if (mounted)
        ScaffoldMessenger.of(context).showSnackBar(SnackBar(
            content: Text('Error: $e'), backgroundColor: AppColors.error));
    } finally {
      if (mounted) setState(() => _downloadingPdf = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: AppColors.background,
      appBar: AppBar(
        title: const Text('Individual Student Report'),
        backgroundColor: AppColors.primary,
      ),
      body: SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(12, 16, 12, 32),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            _buildSearchCard(),
            const SizedBox(height: 16),
            if (_selectedStudent != null) _buildSelectedCard(),
            const SizedBox(height: 16),
            Row(
              children: [
                Expanded(
                  child: ElevatedButton.icon(
                    onPressed: _loadingReport ? null : _viewReport,
                    icon: _loadingReport
                        ? const SizedBox(
                            width: 16,
                            height: 16,
                            child: CircularProgressIndicator(
                                strokeWidth: 2, color: Colors.white))
                        : const Icon(Icons.visibility_outlined, size: 18),
                    label: const Text('View Report'),
                    style: ElevatedButton.styleFrom(
                      backgroundColor: AppColors.primary,
                      padding: const EdgeInsets.symmetric(vertical: 13),
                      shape: RoundedRectangleBorder(
                          borderRadius: BorderRadius.circular(14)),
                    ),
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: ElevatedButton.icon(
                    onPressed: _downloadingPdf ? null : _downloadPdf,
                    icon: _downloadingPdf
                        ? const SizedBox(
                            width: 16,
                            height: 16,
                            child: CircularProgressIndicator(
                                strokeWidth: 2, color: Colors.white))
                        : const Icon(Icons.picture_as_pdf_outlined, size: 18),
                    label: const Text('Download PDF'),
                    style: ElevatedButton.styleFrom(
                      backgroundColor: AppColors.fanta,
                      padding: const EdgeInsets.symmetric(vertical: 13),
                      shape: RoundedRectangleBorder(
                          borderRadius: BorderRadius.circular(14)),
                    ),
                  ),
                ),
              ],
            ),
            const SizedBox(height: 16),
            if (_error != null)
              Container(
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(
                    color: AppColors.error.withOpacity(0.1),
                    borderRadius: BorderRadius.circular(12),
                    border:
                        Border.all(color: AppColors.error.withOpacity(0.3))),
                child: Row(children: [
                  const Icon(Icons.error_outline,
                      color: AppColors.error, size: 18),
                  const SizedBox(width: 8),
                  Expanded(
                      child: Text(_error!,
                          style: const TextStyle(
                              color: AppColors.error, fontSize: 12)))
                ]),
              ),
            if (_loadingReport)
              const Padding(
                  padding: EdgeInsets.all(32),
                  child: Center(
                      child:
                          CircularProgressIndicator(color: AppColors.primary))),
            if (_reportData != null) _buildReportView(),
          ],
        ),
      ),
    );
  }

  Widget _buildSearchCard() {
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
          color: Colors.white,
          borderRadius: BorderRadius.circular(20),
          border: Border.all(color: AppColors.borderLight),
          boxShadow: [
            BoxShadow(
                color: Colors.black.withOpacity(0.02),
                blurRadius: 8,
                offset: const Offset(0, 2))
          ]),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Text('SELECT STUDENT',
              style: TextStyle(
                  fontSize: 11,
                  fontWeight: FontWeight.bold,
                  color: AppColors.textSecondary,
                  letterSpacing: 0.5)),
          const SizedBox(height: 10),
          TextField(
            controller: _searchController,
            onChanged: _onSearchChanged,
            decoration: InputDecoration(
              hintText: 'Search by ID or Name...',
              prefixIcon: const Icon(Icons.search,
                  size: 18, color: AppColors.textSecondary),
              suffixIcon: _searching
                  ? const Padding(
                      padding: EdgeInsets.all(12),
                      child: SizedBox(
                          width: 16,
                          height: 16,
                          child: CircularProgressIndicator(strokeWidth: 2)))
                  : (_searchController.text.isNotEmpty
                      ? IconButton(
                          icon: const Icon(Icons.clear, size: 16),
                          onPressed: () {
                            _searchController.clear();
                            _fetchStudents('');
                          })
                      : null),
              filled: true,
              fillColor: AppColors.background,
              contentPadding:
                  const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
              border: OutlineInputBorder(
                  borderRadius: BorderRadius.circular(14),
                  borderSide: const BorderSide(color: AppColors.border)),
            ),
          ),
          const SizedBox(height: 12),
          if (_students.isEmpty && !_searching)
            const Text('No students found',
                style: TextStyle(fontSize: 12, color: AppColors.textMuted))
          else
            Container(
              constraints: const BoxConstraints(maxHeight: 220),
              decoration: BoxDecoration(
                  color: AppColors.background,
                  borderRadius: BorderRadius.circular(14),
                  border: Border.all(color: AppColors.borderLight)),
              child: ListView.separated(
                shrinkWrap: true,
                itemCount: _students.length,
                separatorBuilder: (_, __) =>
                    const Divider(height: 1, color: AppColors.borderLight),
                itemBuilder: (ctx, i) {
                  final s = _students[i];
                  final isSelected = _selectedStudent != null &&
                      _selectedStudent!['student_id'].toString() ==
                          s['student_id'].toString();
                  return InkWell(
                    onTap: () => setState(() => _selectedStudent = s),
                    child: Container(
                      padding: const EdgeInsets.symmetric(
                          horizontal: 14, vertical: 10),
                      decoration: BoxDecoration(
                          color: isSelected
                              ? AppColors.primary.withOpacity(0.08)
                              : Colors.transparent),
                      child: Row(
                        children: [
                          CircleAvatar(
                              radius: 16,
                              backgroundColor: isSelected
                                  ? AppColors.primary
                                  : AppColors.border,
                              child: Text(
                                  (s['student_name'] ?? 'S')
                                      .toString()
                                      .substring(0, 1)
                                      .toUpperCase(),
                                  style: TextStyle(
                                      fontSize: 12,
                                      fontWeight: FontWeight.bold,
                                      color: isSelected
                                          ? Colors.white
                                          : AppColors.textSecondary))),
                          const SizedBox(width: 10),
                          Expanded(
                            child: Column(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  Text(s['student_name']?.toString() ?? '',
                                      style: const TextStyle(
                                          fontSize: 13,
                                          fontWeight: FontWeight.bold,
                                          color: AppColors.textPrimary),
                                      maxLines: 1,
                                      overflow: TextOverflow.ellipsis),
                                  Text(
                                      'ID: ${s['student_id']} • ${s['course'] ?? ''} ${s['section'] ?? ''}',
                                      style: const TextStyle(
                                          fontSize: 11,
                                          color: AppColors.textSecondary)),
                                ]),
                          ),
                          if (isSelected)
                            const Icon(Icons.check_circle,
                                color: AppColors.primary, size: 18),
                        ],
                      ),
                    ),
                  );
                },
              ),
            ),
        ],
      ),
    );
  }

  Widget _buildSelectedCard() {
    final s = _selectedStudent!;
    return Container(
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
          color: AppColors.primary.withOpacity(0.06),
          borderRadius: BorderRadius.circular(14),
          border: Border.all(color: AppColors.primary.withOpacity(0.2))),
      child: Row(
        children: [
          const Icon(Icons.person, color: AppColors.primary, size: 18),
          const SizedBox(width: 8),
          Expanded(
              child: Text('${s['student_id']} - ${s['student_name']}',
                  style: const TextStyle(
                      fontSize: 13,
                      fontWeight: FontWeight.bold,
                      color: AppColors.primary))),
          InkWell(
              onTap: () => setState(() {
                    _selectedStudent = null;
                    _reportData = null;
                  }),
              child: const Icon(Icons.close,
                  size: 16, color: AppColors.textMuted)),
        ],
      ),
    );
  }

  Widget _buildReportView() {
    final data = _reportData!;
    final student = data.student;
    final grouped = data.groupedByCategory;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        // Student header
        Container(
          padding: const EdgeInsets.all(16),
          decoration: BoxDecoration(
              color: Colors.white,
              borderRadius: BorderRadius.circular(16),
              border: Border.all(color: AppColors.borderLight)),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              const Text('STUDENT PARTICULARS',
                  style: TextStyle(
                      fontSize: 11,
                      fontWeight: FontWeight.bold,
                      color: AppColors.textSecondary,
                      letterSpacing: 0.5)),
              const SizedBox(height: 10),
              _infoRow('Name', student.studentName),
              _infoRow('ID', student.studentId),
              _infoRow('Course', student.course ?? '-'),
              _infoRow('Section', student.section ?? '-'),
              _infoRow(
                'Branch',
                (student.branchName != null &&
                        student.branchName!.trim().isNotEmpty)
                    ? student.branchName!
                    : (student.campus != null &&
                            student.campus!.trim().isNotEmpty)
                        ? student.campus!
                        : '-',
              ),
            ],
          ),
        ),
        const SizedBox(height: 16),
        // Consolidated marks per category
        ...grouped.entries
            .map((entry) => _buildCategoryCard(data, entry.key, entry.value)),
      ],
    );
  }

  Widget _buildCategoryCard(
    IndividualReportResponse data,
    String category,
    List<IndividualReportRow> rows,
  ) {
    // Exact PDF Blade logic: show subject only if r/w/l/tot > 0 in at least one row
    final visibleSubjects = _subjectLabels.keys
        .where((key) => rows.any((r) => r.hasSubjectData(key)))
        .toList();
    final showSubjectCols = visibleSubjects.length > 1;
    final avgLabels = data.getCategoryAverageLabels(rows);

    return Container(
      margin: const EdgeInsets.only(bottom: 14),
      clipBehavior: Clip.antiAlias,
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: AppColors.borderLight),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Container(
            width: double.infinity,
            padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
            color: const Color(0xFFF8FAFC),
            child: Text(
              category.toUpperCase(),
              style: const TextStyle(
                fontSize: 12,
                fontWeight: FontWeight.bold,
                color: AppColors.primary,
              ),
            ),
          ),
          LayoutBuilder(
            builder: (context, constraints) {
              // Calculate responsive min width so fewer columns stretch nicely
              // and many columns scroll horizontally smoothly
              final colCount = showSubjectCols ? visibleSubjects.length : 0;
              final minTableWidth = 34 + 74 + 125 + (colCount * 64) + 72;
              final tableWidth = constraints.maxWidth > minTableWidth
                  ? constraints.maxWidth
                  : minTableWidth.toDouble();

              final columnWidths = <int, TableColumnWidth>{
                0: const FixedColumnWidth(36), // S.No
                1: const FixedColumnWidth(76), // Date
                2: const FlexColumnWidth(2.2), // Exam
              };
              int idx = 3;
              if (showSubjectCols) {
                for (final _ in visibleSubjects) {
                  columnWidths[idx++] = const FlexColumnWidth(1.0);
                }
              }
              columnWidths[idx] = const FlexColumnWidth(1.2); // Total

              return SingleChildScrollView(
                scrollDirection: Axis.horizontal,
                child: SizedBox(
                  width: tableWidth,
                  child: Table(
                    columnWidths: columnWidths,
                    border: TableBorder(
                      horizontalInside:
                          BorderSide(color: AppColors.borderLight, width: 0.8),
                      verticalInside: BorderSide(
                          color: AppColors.borderLight.withOpacity(0.5),
                          width: 0.5),
                    ),
                    defaultVerticalAlignment: TableCellVerticalAlignment.middle,
                    children: [
                      // Header row
                      TableRow(
                        decoration:
                            const BoxDecoration(color: Color(0xFF334155)),
                        children: [
                          _headerCell('S.No'),
                          _headerCell('Date'),
                          _headerCell('Exam', alignLeft: true),
                          if (showSubjectCols)
                            ...visibleSubjects
                                .map((k) => _headerCell(_subjectLabels[k]!)),
                          _headerCell('Total'),
                        ],
                      ),
                      // Data rows
                      ...rows.asMap().entries.map((e) {
                        final rowIndex = e.key;
                        final r = e.value;
                        final bg = rowIndex.isEven
                            ? Colors.white
                            : const Color(0xFFF8FAFC);
                        return TableRow(
                          decoration: BoxDecoration(color: bg),
                          children: [
                            _dataCell('${rowIndex + 1}.'),
                            _dataCell(r.formattedDate, fontSize: 10.5),
                            _dataCell(
                              r.subject,
                              alignLeft: true,
                              fontSize: 10.5,
                              maxLines: 2,
                            ),
                            if (showSubjectCols)
                              ...visibleSubjects.map(
                                  (k) => _dataCell(r.getSubjectDisplay(k))),
                            _dataCell(r.netTot?.toString() ?? 'AB', bold: true),
                          ],
                        );
                      }),
                      // Average row (PDF logic: avg / max)
                      if (rows.isNotEmpty)
                        TableRow(
                          decoration:
                              const BoxDecoration(color: Color(0xFFE2E8F0)),
                          children: [
                            _dataCell('Avg', bold: true, fontSize: 11),
                            _dataCell(''),
                            _dataCell(''),
                            if (showSubjectCols)
                              ...visibleSubjects.map(
                                (k) => _dataCell(
                                  avgLabels[k] ?? '-',
                                  bold: true,
                                  fontSize: 10.5,
                                ),
                              ),
                            _dataCell(
                              avgLabels['total'] ?? '-',
                              bold: true,
                              fontSize: 10.5,
                            ),
                          ],
                        ),
                    ],
                  ),
                ),
              );
            },
          ),
        ],
      ),
    );
  }

  Widget _headerCell(String text, {bool alignLeft = false}) {
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 10),
      child: Text(
        text,
        textAlign: alignLeft ? TextAlign.left : TextAlign.center,
        style: const TextStyle(
          fontSize: 11,
          fontWeight: FontWeight.bold,
          color: Colors.white,
        ),
      ),
    );
  }

  Widget _dataCell(
    String text, {
    bool alignLeft = false,
    bool bold = false,
    double fontSize = 11.5,
    int maxLines = 1,
  }) {
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 9),
      child: Text(
        text,
        textAlign: alignLeft ? TextAlign.left : TextAlign.center,
        maxLines: maxLines,
        overflow: TextOverflow.ellipsis,
        style: TextStyle(
          fontSize: fontSize,
          fontWeight: bold ? FontWeight.bold : FontWeight.normal,
          color: AppColors.textPrimary,
        ),
      ),
    );
  }

  Widget _infoRow(String label, String value) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 6),
      child: Row(
        children: [
          SizedBox(
              width: 90,
              child: Text(label,
                  style: const TextStyle(
                      fontSize: 12, color: AppColors.textSecondary))),
          const Text(': ',
              style: TextStyle(fontSize: 12, color: AppColors.textSecondary)),
          Expanded(
              child: Text(value,
                  style: const TextStyle(
                      fontSize: 12,
                      fontWeight: FontWeight.w600,
                      color: AppColors.textPrimary))),
        ],
      ),
    );
  }
}
