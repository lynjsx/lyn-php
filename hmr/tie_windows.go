package main

import (
	"os"
	"syscall"
	"unsafe"
)

const (
	jobExtendedLimitInformation = 9
	jobKillOnClose              = 0x2000
	processTerminate            = 0x0001
	processSetQuota             = 0x0100
)

type jobBasicLimits struct {
	perProcessUserTime, perJobUserTime int64
	flags                              uint32
	minWorkingSet, maxWorkingSet       uintptr
	activeProcesses                    uint32
	affinity                           uintptr
	priorityClass, schedulingClass     uint32
}

type jobExtendedLimits struct {
	basic                                       jobBasicLimits
	io                                          [6]uint64
	processMemory, jobMemory, peakProc, peakJob uintptr
}

// tieToThis makes Windows end the PHP server when this program ends, however it ends. Nothing there can ask a program
// to stop as SIGTERM does (an editor, a task runner or PHP's proc_terminate ends it at once, before any deferred
// call), and the server would go on and keep its port. The job's handle is never closed here: Windows closes it when
// this program is gone, and ends what is in the job. Without a job (it can't be made) all else works as before.
func tieToThis(p *os.Process) {
	kernel := syscall.NewLazyDLL("kernel32.dll")
	job, _, _ := kernel.NewProc("CreateJobObjectW").Call(0, 0)
	if job == 0 {
		return
	}
	limits := jobExtendedLimits{basic: jobBasicLimits{flags: jobKillOnClose}}
	ok, _, _ := kernel.NewProc("SetInformationJobObject").Call(job, jobExtendedLimitInformation, uintptr(unsafe.Pointer(&limits)), unsafe.Sizeof(limits))
	if ok == 0 {
		return
	}
	process, err := syscall.OpenProcess(processTerminate|processSetQuota, false, uint32(p.Pid))
	if err != nil {
		return
	}
	defer syscall.CloseHandle(process)
	_, _, _ = kernel.NewProc("AssignProcessToJobObject").Call(job, uintptr(process))
}
